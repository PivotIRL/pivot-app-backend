<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationWorkshop;
use App\Organization\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * Workshops share their behaviour with events (see the event tests), so this file checks what is
 * specific to workshops: the routes, permissions, required capacity, facilitator, audit names,
 * and the storage folder.
 */
class OrganizationWorkshopTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        Storage::fake('public');
        $this->organization = Organization::factory()->create(['timezone' => 'Australia/Sydney']);
    }

    // Access

    public function test_a_token_is_required_on_every_route(): void
    {
        $workshop = $this->makeWorkshop();

        $this->getJson($this->url())->assertUnauthorized();
        $this->getJson($this->url($workshop))->assertUnauthorized();
        $this->postJson($this->url(), $this->payload())->assertUnauthorized();
        $this->patchJson($this->url($workshop), ['title' => 'New title'])->assertUnauthorized();
        $this->deleteJson($this->url($workshop))->assertUnauthorized();
        $this->post($this->url($workshop).'/image', [], ['Accept' => 'application/json'])->assertUnauthorized();
    }

    #[DataProvider('viewers')]
    public function test_view_permission_lists_and_shows(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsDashboard($pivotRole ? $this->makeStaff($pivotRole) : $this->makeOrgUser($this->organization, $orgRole));

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', $workshop->id);
        $this->getJson($this->url($workshop))->assertOk()->assertJsonPath('data.id', $workshop->id);
    }

    public static function viewers(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, null],
            'admin' => [OrganizationRole::ORG_ADMIN, null],
            'super admin' => [null, PivotRole::PIVOT_SUPER_ADMIN],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    public function test_an_analyst_can_read_published_workshops_but_not_drafts_or_creators(): void
    {
        $published = $this->makeWorkshop(['status' => 'published']);
        $draft = $this->makeWorkshop(['status' => 'draft']);
        $this->actingAsRole(OrganizationRole::ORG_ANALYST);

        $rows = $this->getJson($this->url())->assertOk()->json('data');
        $this->assertSame([$published->id], array_map('intval', array_column($rows, 'id')));
        $this->assertArrayNotHasKey('created_by', $rows[0]);
        $this->getJson($this->url($published))->assertOk();
        $this->getJson($this->url($draft))->assertNotFound();
    }

    #[DataProvider('rolesWithoutManage')]
    public function test_roles_without_manage_permission_cannot_change_workshops(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsDashboard($pivotRole ? $this->makeStaff($pivotRole) : $this->makeOrgUser($this->organization, $orgRole));

        $this->postJson($this->url(), $this->payload())->assertForbidden();
        $this->patchJson($this->url($workshop), ['title' => 'New title'])->assertForbidden();
        $this->deleteJson($this->url($workshop))->assertForbidden();
        $this->upload($workshop)->assertForbidden();

        $this->assertSame(1, OrganizationWorkshop::query()->count());
        $this->assertSame(0, OrganizationAuditLog::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public static function rolesWithoutManage(): array
    {
        return [
            'analyst' => [OrganizationRole::ORG_ANALYST, null],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    public function test_another_organizations_workshop_is_not_found(): void
    {
        $other = OrganizationWorkshop::factory()->create(['title' => 'Theirs']);
        $this->actingAsAdmin();

        $this->getJson($this->url($other))->assertNotFound()->assertExactJson(['message' => 'Workshop not found.']);
        $this->patchJson($this->url($other), ['title' => 'Mine now'])->assertNotFound();
        $this->deleteJson($this->url($other))->assertNotFound();
        $this->upload($other)->assertNotFound();

        $this->assertSame('Theirs', $other->fresh()->title);
        $this->getJson($this->url())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_admin_of_another_organization_cannot_reach_this_one(): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsDashboard($this->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_OWNER));

        foreach ([$this->url(), $this->url($workshop)] as $url) {
            $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'Organization not found.']);
        }
    }

    public function test_workshops_and_events_are_separate(): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->create();
        $workshop = $this->makeWorkshop();
        $this->actingAsAdmin();

        // An event's ID is not a workshop, and the other way round.
        $this->getJson($this->url().'/'.$event->id)->assertNotFound();
        $this->getJson("/api/v1/organizations/{$this->organization->id}/events/{$workshop->id}")->assertNotFound();
        $this->getJson($this->url())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $workshop->id);
    }

    // Read

    public function test_a_record_has_the_documented_fields(): void
    {
        $creator = $this->makeUser();
        $workshop = $this->makeWorkshop([
            'facilitator_name' => 'Aoife Byrne',
            'capacity' => 20,
            'created_by' => $creator->id,
            'starts_at' => '2027-02-03 14:00:00',
            'ends_at' => '2027-02-03 16:00:00',
        ]);
        $this->actingAsAdmin();

        $data = $this->getJson($this->url($workshop))->assertOk()->json('data');

        $this->assertSame([
            'id', 'title', 'description', 'facilitator_name', 'format', 'location', 'meeting_url', 'starts_at', 'ends_at',
            'capacity', 'image_url', 'status', 'registered_count', 'created_by', 'created_at', 'updated_at',
        ], array_keys($data));
        $this->assertSame('Aoife Byrne', $data['facilitator_name']);
        $this->assertSame(20, $data['capacity']);
        $this->assertSame('2027-02-03T14:00:00.000000Z', $data['starts_at']);
        $this->assertSame(0, $data['registered_count']);
        $this->assertSame(['id' => $creator->id, 'name' => $creator->name], $data['created_by']);
    }

    public function test_filters_sort_search_and_pagination(): void
    {
        $past = $this->makeWorkshop(['title' => 'Old session', 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHour()]);
        $soon = $this->makeWorkshop(['title' => 'Stress and Sleep', 'status' => 'published', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
        $later = $this->makeWorkshop(['title' => 'Focus 100% session', 'starts_at' => now()->addDays(9), 'ends_at' => now()->addDays(10)]);
        $this->actingAsAdmin();

        $this->assertIds([$soon, $later], '?when=upcoming');
        $this->assertIds([$past], '?when=past');
        $this->assertIds([$later, $soon, $past], '');
        $this->assertIds([$soon], '?status=published');
        $this->assertIds([$soon], '?search=SLEEP');
        $this->assertIds([$later], '?search=%25');

        $this->getJson($this->url('?per_page=2&page=2'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3);
        $this->getJson($this->url('?per_page=101'))->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson($this->url('?status=archived'))->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    // Create

    public function test_it_creates_a_workshop_and_audits_it(): void
    {
        $admin = $this->actingAsAdmin();

        $this->postJson($this->url(), $this->payload([
            'starts_at' => '2027-02-04T01:00:00+11:00',
            'ends_at' => '2027-02-04T03:00:00+11:00',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.facilitator_name', 'Aoife Byrne')
            ->assertJsonPath('data.capacity', 20)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.starts_at', '2027-02-03T14:00:00.000000Z')
            ->assertJsonPath('data.created_by.id', $admin->id);

        $workshop = OrganizationWorkshop::query()->sole();
        $this->assertSame($this->organization->id, $workshop->organization_id);

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_WORKSHOP_CREATED)->sole();
        $this->assertSame('organization_workshop', $log->target_type);
        $this->assertSame((string) $workshop->id, $log->target_id);
        $this->assertSame(['title' => $workshop->title], $log->metadata);
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_input_is_rejected(array $overrides, string $field): void
    {
        $this->actingAsAdmin();

        $this->postJson($this->url(), $this->payload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, OrganizationWorkshop::query()->count());
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public static function invalidPayloads(): array
    {
        return [
            'no facilitator' => [['facilitator_name' => null], 'facilitator_name'],
            'long facilitator' => [['facilitator_name' => str_repeat('a', 121)], 'facilitator_name'],
            'no capacity' => [['capacity' => null], 'capacity'],
            'zero capacity' => [['capacity' => 0], 'capacity'],
            'capacity too high' => [['capacity' => 10001], 'capacity'],
            'text capacity' => [['capacity' => 'many'], 'capacity'],
            'short title' => [['title' => 'ab'], 'title'],
            'in person without location' => [['location' => null], 'location'],
            'online without link' => [['format' => 'online'], 'meeting_url'],
            'http link' => [['format' => 'online', 'meeting_url' => 'http://meet.example.com'], 'meeting_url'],
            'date without timezone' => [['starts_at' => '2027-02-03T14:00:00'], 'starts_at'],
            'start in the past' => [['starts_at' => '2026-11-30T10:00:00Z'], 'starts_at'],
            'end before start' => [['ends_at' => '2027-02-03T13:00:00Z'], 'ends_at'],
            'created cancelled' => [['status' => 'cancelled'], 'status'],
        ];
    }

    public function test_the_capacity_limits_are_inclusive_and_events_keep_theirs_optional(): void
    {
        $this->actingAsAdmin();

        $this->postJson($this->url(), $this->payload(['capacity' => 1]))->assertCreated();
        $this->postJson($this->url(), $this->payload(['capacity' => 10000]))->assertCreated();

        // An event may still have no capacity.
        $this->postJson("/api/v1/organizations/{$this->organization->id}/events", [
            'title' => 'Town hall', 'description' => 'All hands.', 'category' => 'town_hall', 'format' => 'in_person',
            'location' => 'Main office', 'starts_at' => '2027-02-03T14:00:00Z', 'ends_at' => '2027-02-03T15:00:00Z',
            'capacity' => null, 'status' => 'draft',
        ])->assertCreated()->assertJsonPath('data.capacity', null);
    }

    // Edit

    public function test_it_updates_only_the_fields_sent(): void
    {
        $workshop = $this->makeWorkshop(['title' => 'Old title', 'facilitator_name' => 'Aoife Byrne', 'capacity' => 20]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($workshop), ['facilitator_name' => 'Sean Murphy', 'capacity' => 12])
            ->assertOk()
            ->assertJsonPath('data.title', 'Old title')
            ->assertJsonPath('data.facilitator_name', 'Sean Murphy')
            ->assertJsonPath('data.capacity', 12);

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_WORKSHOP_UPDATED)->sole();
        $this->assertSame(['title' => 'Old title', 'changed' => ['facilitator_name', 'capacity']], $log->metadata);
    }

    public function test_capacity_and_facilitator_cannot_be_cleared(): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsAdmin();

        $this->patchJson($this->url($workshop), ['capacity' => null])->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->patchJson($this->url($workshop), ['capacity' => 0])->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->patchJson($this->url($workshop), ['facilitator_name' => ''])->assertUnprocessable()->assertJsonValidationErrors('facilitator_name');

        $this->assertSame(20, $workshop->fresh()->capacity);
        $this->assertSame(0, OrganizationAuditLog::query()->count());
    }

    public function test_the_shared_edit_rules_apply_to_workshops(): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsAdmin();

        // Format rules use the resulting record.
        $this->patchJson($this->url($workshop), ['format' => 'hybrid'])->assertUnprocessable()->assertJsonValidationErrors('meeting_url');

        // Status changes: draft to published, then no way back.
        $this->patchJson($this->url($workshop), ['status' => 'published'])->assertOk();
        $this->patchJson($this->url($workshop), ['status' => 'draft'])
            ->assertConflict()
            ->assertExactJson(['message' => 'A published workshop cannot be changed to draft.']);

        // Cancelling is audited as a cancel, and cancelled is final.
        $this->patchJson($this->url($workshop), ['status' => 'cancelled'])->assertOk();
        $this->patchJson($this->url($workshop), ['status' => 'published'])->assertConflict();

        $this->assertSame(
            [AuditAction::ORGANIZATION_WORKSHOP_UPDATED, AuditAction::ORGANIZATION_WORKSHOP_CANCELLED],
            OrganizationAuditLog::query()->where('target_type', 'organization_workshop')->orderBy('id')->get()->pluck('action')->all(),
        );
    }

    public function test_an_ended_workshop_cannot_be_edited(): void
    {
        $workshop = $this->makeWorkshop(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinute()]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($workshop), ['title' => 'Too late'])
            ->assertConflict()
            ->assertExactJson(['message' => 'This workshop has ended and can no longer be edited.']);
    }

    // Delete

    public function test_it_deletes_a_workshop_with_its_image_and_audits_it(): void
    {
        $workshop = $this->makeWorkshop();
        $path = $this->giveImage($workshop);
        $keep = $this->giveImage($this->makeWorkshop());
        $this->actingAsAdmin();

        $this->deleteJson($this->url($workshop))->assertNoContent();

        $this->assertModelMissing($workshop);
        $this->assertSame([$keep], Storage::disk('public')->allFiles());
        Storage::disk('public')->assertMissing($path);
        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_WORKSHOP_DELETED)->sole();
        $this->assertSame(['title' => $workshop->title], $log->metadata);
    }

    public function test_a_failed_delete_keeps_the_workshop_and_its_image(): void
    {
        $workshop = $this->makeWorkshop();
        $path = $this->giveImage($workshop);
        $this->actingAsAdmin();

        $this->mock(AuditLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('audit failed'));

        $this->deleteJson($this->url($workshop))->assertStatus(500);

        $this->assertModelExists($workshop);
        $this->assertSame([$path], Storage::disk('public')->allFiles());
    }

    // Image

    public function test_it_stores_the_image_under_the_workshops_folder(): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsAdmin();

        $response = $this->upload($workshop)->assertOk()->assertJsonPath('data.id', $workshop->id);

        $path = $workshop->fresh()->image_path;
        $this->assertMatchesRegularExpression('#^organizations/'.$this->organization->id.'/workshops/[A-Za-z0-9]{40}\.jpg$#', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(Storage::disk('public')->url($path), $response->json('data.image_url'));

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_WORKSHOP_UPDATED)->sole();
        $this->assertSame(['title' => $workshop->title, 'changed' => ['image_path']], $log->metadata);
    }

    public function test_replacing_the_image_keeps_only_the_new_one(): void
    {
        $workshop = $this->makeWorkshop();
        $old = $this->giveImage($workshop);
        $this->actingAsAdmin();

        $this->upload($workshop)->assertOk();

        $new = $workshop->fresh()->image_path;
        $this->assertNotSame($old, $new);
        $this->assertSame([$new], Storage::disk('public')->allFiles());
    }

    public function test_an_invalid_or_oversized_image_is_rejected(): void
    {
        $workshop = $this->makeWorkshop();
        $this->actingAsAdmin();

        $this->upload($workshop, UploadedFile::fake()->image('a.gif'))->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->upload($workshop, UploadedFile::fake()->image('big.jpg')->size(5121))->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->upload($workshop, null)->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_an_ended_workshop_cannot_get_a_new_image(): void
    {
        $workshop = $this->makeWorkshop(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinute()]);
        $old = $this->giveImage($workshop);
        $this->actingAsAdmin();

        $this->upload($workshop)
            ->assertConflict()
            ->assertExactJson(['message' => 'This workshop has ended and can no longer be edited.']);

        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    public function test_a_failed_database_change_removes_the_new_image_and_keeps_the_old_one(): void
    {
        $workshop = $this->makeWorkshop();
        $old = $this->giveImage($workshop);
        $this->actingAsAdmin();

        $this->mock(AuditLogger::class)->shouldReceive('record')->andThrow(new RuntimeException('audit failed'));

        $this->upload($workshop)->assertStatus(500);

        $this->assertSame($old, $workshop->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    public function test_a_failed_store_keeps_the_old_image(): void
    {
        $workshop = $this->makeWorkshop();
        $old = $this->giveImage($workshop);
        $this->actingAsAdmin();

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('putFile')->once()->andReturn(false);
        Storage::set('public', $disk);

        $this->upload($workshop)
            ->assertStatus(500)
            ->assertExactJson(['message' => 'The image could not be saved. Please try again.']);

        $this->assertSame($old, $workshop->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    // Helpers

    private function url(OrganizationWorkshop|string|null $target = null): string
    {
        $base = "/api/v1/organizations/{$this->organization->id}/workshops";

        return match (true) {
            $target instanceof OrganizationWorkshop => "{$base}/{$target->id}",
            is_string($target) => $base.$target,
            default => $base,
        };
    }

    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Managing stress at work',
            'description' => 'Practical tools for spotting and handling stress.',
            'facilitator_name' => 'Aoife Byrne',
            'format' => 'in_person',
            'location' => 'Training room',
            'meeting_url' => null,
            'starts_at' => '2027-02-03T14:00:00Z',
            'ends_at' => '2027-02-03T16:00:00Z',
            'capacity' => 20,
            'status' => 'draft',
            ...$overrides,
        ];
    }

    private function makeWorkshop(array $attributes = []): OrganizationWorkshop
    {
        return OrganizationWorkshop::factory()->for($this->organization)->create($attributes);
    }

    private function upload(OrganizationWorkshop $workshop, ?UploadedFile $file = null): TestResponse
    {
        // With no second argument the upload is a valid default image. An explicit null sends no image field at all.
        if (func_num_args() === 1) {
            $file = UploadedFile::fake()->image('photo.jpg', 40, 30);
        }

        return $this->post($this->url($workshop).'/image', $file ? ['image' => $file] : [], ['Accept' => 'application/json']);
    }

    /** Puts a file on the fake disk and points the workshop at it. */
    private function giveImage(OrganizationWorkshop $workshop): string
    {
        $path = "organizations/{$workshop->organization_id}/workshops/".str()->random(40).'.jpg';
        Storage::disk('public')->put($path, 'old image');
        $workshop->forceFill(['image_path' => $path])->save();

        return $path;
    }

    private function actingAsAdmin(): User
    {
        $admin = $this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN);
        $this->actingAsDashboard($admin);

        return $admin;
    }

    private function actingAsRole(OrganizationRole $role): void
    {
        $this->actingAsDashboard($this->makeOrgUser($this->organization, $role));
    }

    /** @param  list<OrganizationWorkshop>  $expected */
    private function assertIds(array $expected, string $query): void
    {
        $this->assertSame(
            array_map(fn (OrganizationWorkshop $workshop) => $workshop->id, $expected),
            $this->getJson($this->url($query))->assertOk()->json('data.*.id'),
            "Unexpected records for [{$query}].",
        );
    }
}
