<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationEventImageTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        Storage::fake('public');
        $this->organization = Organization::factory()->create();
    }

    // Access

    public function test_a_token_is_required(): void
    {
        $this->post($this->url($this->makeEvent()), ['image' => $this->jpg()], ['Accept' => 'application/json'])
            ->assertUnauthorized();
    }

    #[DataProvider('rolesWithoutManage')]
    public function test_roles_without_manage_permission_cannot_upload(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $event = $this->makeEvent();
        $this->actingAsDashboard($pivotRole
            ? $this->makeStaff($pivotRole)
            : $this->makeOrgUser($this->organization, $orgRole));

        $this->upload($event, $this->jpg())->assertForbidden();

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNull($event->fresh()->image_path);
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public static function rolesWithoutManage(): array
    {
        return [
            'analyst' => [OrganizationRole::ORG_ANALYST, null],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    public function test_another_organizations_event_is_not_found_and_nothing_is_stored(): void
    {
        $other = OrganizationEvent::factory()->create();
        $this->actingAsAdmin();

        $this->upload($other, $this->jpg())->assertNotFound()->assertExactJson(['message' => 'Event not found.']);

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNull($other->fresh()->image_path);
    }

    public function test_an_admin_of_another_organization_cannot_reach_this_one(): void
    {
        $event = $this->makeEvent();
        $this->actingAsDashboard($this->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_OWNER));

        $this->upload($event, $this->jpg())->assertNotFound()->assertExactJson(['message' => 'Organization not found.']);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    // Upload

    #[DataProvider('acceptedImages')]
    public function test_it_stores_the_image_and_returns_the_event(string $name, string $extension): void
    {
        $event = $this->makeEvent(['title' => 'Wellbeing talk']);
        $admin = $this->actingAsAdmin();

        $response = $this->upload($event, UploadedFile::fake()->image($name, 40, 30))
            ->assertOk()
            ->assertJsonPath('data.id', $event->id)
            ->assertJsonPath('data.title', 'Wellbeing talk');

        $path = $event->fresh()->image_path;
        $this->assertMatchesRegularExpression(
            '#^organizations/'.$this->organization->id.'/events/[A-Za-z0-9]{40}\.'.$extension.'$#',
            $path,
        );
        Storage::disk('public')->assertExists($path);
        $this->assertSame([$path], Storage::disk('public')->allFiles());
        $this->assertSame(Storage::disk('public')->url($path), $response->json('data.image_url'));

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_EVENT_UPDATED)->sole();
        $this->assertSame($admin->id, $log->actor_user_id);
        $this->assertSame(['title' => 'Wellbeing talk', 'changed' => ['image_path']], $log->metadata);
    }

    public static function acceptedImages(): array
    {
        return [
            'jpg' => ['photo.jpg', 'jpg'],
            'jpeg' => ['photo.jpeg', 'jpg'],
            'png' => ['photo.png', 'png'],
            'webp' => ['photo.webp', 'webp'],
            'upper case name' => ['PHOTO.JPG', 'jpg'],
        ];
    }

    public function test_the_uploaded_name_is_never_used(): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->upload($event, UploadedFile::fake()->image('../../../escape me.php.png'))->assertOk();

        $path = $event->fresh()->image_path;
        $this->assertStringStartsWith("organizations/{$this->organization->id}/events/", $path);
        $this->assertStringNotContainsString('escape', $path);
        $this->assertStringNotContainsString('..', $path);
        $this->assertStringEndsWith('.png', $path);
    }

    public function test_the_size_limit_is_five_megabytes_inclusive(): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->upload($event, UploadedFile::fake()->image('big.jpg')->size(5121))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->upload($event, UploadedFile::fake()->image('limit.jpg')->size(5120))->assertOk();
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    #[DataProvider('rejectedUploads')]
    public function test_other_files_are_rejected(?callable $file): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->upload($event, $file ? $file() : null)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNull($event->fresh()->image_path);
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public static function rejectedUploads(): array
    {
        return [
            'no file' => [null],
            'gif' => [fn () => UploadedFile::fake()->image('a.gif')],
            'svg' => [fn () => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')],
            'pdf' => [fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
            // The type comes from the contents, so renaming a script does not make it an image.
            'script named jpg' => [function () {
                $path = tempnam(sys_get_temp_dir(), 'img');
                file_put_contents($path, '<?php echo "not an image";');

                return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
            }],
        ];
    }

    // Replace

    public function test_replacing_keeps_only_the_new_image(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $this->upload($event, $this->jpg())->assertOk();

        $new = $event->fresh()->image_path;
        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertMissing($old);
        $this->assertSame([$new], Storage::disk('public')->allFiles());

        $this->upload($event, UploadedFile::fake()->image('third.png'))->assertOk();
        $this->assertSame([$event->fresh()->image_path], Storage::disk('public')->allFiles());
    }

    public function test_the_response_after_replacing_points_at_the_new_image(): void
    {
        $event = $this->makeEvent();
        $this->giveImage($event);
        $this->actingAsAdmin();

        $response = $this->upload($event, $this->jpg())->assertOk();

        $this->assertStringEndsWith($event->fresh()->image_path, $response->json('data.image_url'));
    }

    public function test_a_failed_store_leaves_the_event_and_its_image_untouched(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('putFile')->once()->andReturn(false);
        Storage::set('public', $disk);

        $this->upload($event, $this->jpg())
            ->assertStatus(500)
            ->assertExactJson(['message' => 'The image could not be saved. Please try again.']);

        $this->assertSame($old, $event->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public function test_a_failed_database_change_removes_the_new_file_and_keeps_the_old_image(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $this->mock(AuditLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('audit failed'));

        $this->upload($event, $this->jpg())->assertStatus(500);

        $this->assertSame($old, $event->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    public function test_a_failure_removing_the_old_file_does_not_fail_the_request(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('delete')->with($old)->once()->andReturn(false);
        Storage::set('public', $disk);
        Log::spy();

        $this->upload($event, $this->jpg())->assertOk();

        $new = $event->fresh()->image_path;
        $this->assertNotSame($old, $new);
        Log::shouldHaveReceived('warning')->once();
        // The unused file stays behind and is logged, but the event never points at a missing file.
        $this->assertEqualsCanonicalizing([$old, $new], Storage::disk('public')->allFiles());
    }

    // Ended and cancelled

    public function test_an_ended_event_cannot_get_a_new_image(): void
    {
        $event = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()]);
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $this->upload($event, $this->jpg())
            ->assertConflict()
            ->assertExactJson(['message' => 'This event has ended and can no longer be edited.']);

        $this->assertSame($old, $event->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public function test_an_event_that_ends_during_the_upload_gets_no_new_image(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        // The record the request loaded still looks upcoming, but the saved row has ended.
        $event->newQuery()->whereKey($event->id)->update(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinute()]);

        $this->upload($event, $this->jpg())->assertConflict();

        $this->assertSame($old, $event->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    #[DataProvider('editableStates')]
    public function test_running_and_cancelled_events_can_get_an_image(string $state): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->{$state}()->create();
        $this->actingAsAdmin();

        $this->upload($event, $this->jpg())->assertOk();

        $this->assertNotNull($event->fresh()->image_path);
    }

    public static function editableStates(): array
    {
        return ['cancelled' => ['cancelled'], 'published' => ['published']];
    }

    public function test_a_running_event_can_get_an_image(): void
    {
        $event = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->actingAsAdmin();

        $this->upload($event, $this->jpg())->assertOk();
    }

    // The image path is not editable through the event endpoint

    public function test_the_image_path_cannot_be_set_through_a_normal_edit(): void
    {
        $event = $this->makeEvent();
        $old = $this->giveImage($event);
        $this->actingAsAdmin();

        $this->patchJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}", [
            'title' => 'Renamed',
            'image_path' => 'organizations/1/events/other.jpg',
            'image_url' => 'https://example.com/x.jpg',
        ])->assertOk();

        $this->assertSame($old, $event->fresh()->image_path);
    }

    // Delete

    public function test_deleting_an_event_deletes_its_image(): void
    {
        $event = $this->makeEvent();
        $this->giveImage($event);
        $keep = $this->giveImage($this->makeEvent());
        $this->actingAsAdmin();

        $this->deleteJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}")->assertNoContent();

        $this->assertModelMissing($event);
        $this->assertSame([$keep], Storage::disk('public')->allFiles());
    }

    public function test_deleting_an_ended_event_deletes_its_image(): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->past()->create();
        $this->giveImage($event);
        $this->actingAsAdmin();

        $this->deleteJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}")->assertNoContent();

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_failed_delete_keeps_both_the_event_and_its_image(): void
    {
        $event = $this->makeEvent();
        $path = $this->giveImage($event);
        $this->actingAsAdmin();

        $this->mock(AuditLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('audit failed'));

        $this->deleteJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}")->assertStatus(500);

        $this->assertModelExists($event);
        $this->assertSame([$path], Storage::disk('public')->allFiles());
    }

    public function test_a_failure_removing_the_file_of_a_deleted_event_does_not_fail_the_request(): void
    {
        $event = $this->makeEvent();
        $path = $this->giveImage($event);
        $this->actingAsAdmin();

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('delete')->with($path)->once()->andReturn(false);
        Storage::set('public', $disk);
        Log::spy();

        $this->deleteJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}")->assertNoContent();

        $this->assertModelMissing($event);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_deleting_an_event_without_an_image_works(): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->deleteJson("/api/v1/organizations/{$this->organization->id}/events/{$event->id}")->assertNoContent();

        $this->assertModelMissing($event);
    }

    // Helpers

    private function url(OrganizationEvent $event): string
    {
        return "/api/v1/organizations/{$this->organization->id}/events/{$event->id}/image";
    }

    private function upload(OrganizationEvent $event, ?UploadedFile $file): \Illuminate\Testing\TestResponse
    {
        return $this->post($this->url($event), $file ? ['image' => $file] : [], ['Accept' => 'application/json']);
    }

    private function jpg(): UploadedFile
    {
        return UploadedFile::fake()->image('photo.jpg', 40, 30);
    }

    private function makeEvent(array $attributes = []): OrganizationEvent
    {
        return OrganizationEvent::factory()->for($this->organization)->create($attributes);
    }

    /** Puts a file on the fake disk and points the event at it. */
    private function giveImage(OrganizationEvent $event): string
    {
        $path = "organizations/{$this->organization->id}/events/".str()->random(40).'.jpg';
        Storage::disk('public')->put($path, 'old image');
        $event->forceFill(['image_path' => $path])->save();

        return $path;
    }

    private function actingAsAdmin(): User
    {
        $admin = $this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN);
        $this->actingAsDashboard($admin);

        return $admin;
    }
}
