<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationEventWriteTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        $this->organization = Organization::factory()->create(['timezone' => 'Australia/Sydney']);
    }

    // Access

    public function test_a_token_is_required(): void
    {
        $event = $this->makeEvent();

        $this->postJson($this->url(), $this->payload())->assertUnauthorized();
        $this->patchJson($this->url($event), ['title' => 'New title'])->assertUnauthorized();
        $this->deleteJson($this->url($event))->assertUnauthorized();
    }

    #[DataProvider('rolesWithoutManage')]
    public function test_roles_without_manage_permission_cannot_change_events(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $event = $this->makeEvent();
        $this->actingAsDashboard($pivotRole
            ? $this->makeStaff($pivotRole)
            : $this->makeOrgUser($this->organization, $orgRole));

        $this->postJson($this->url(), $this->payload())->assertForbidden();
        $this->patchJson($this->url($event), ['title' => 'New title'])->assertForbidden();
        $this->deleteJson($this->url($event))->assertForbidden();

        $this->assertSame(1, OrganizationEvent::query()->count());
        $this->assertSame([], $this->auditedActions());
    }

    public static function rolesWithoutManage(): array
    {
        return [
            'analyst' => [OrganizationRole::ORG_ANALYST, null],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    public function test_another_organizations_event_cannot_be_changed(): void
    {
        $other = OrganizationEvent::factory()->create(['title' => 'Theirs']);
        $this->actingAsAdmin();

        $this->patchJson($this->url($other), ['title' => 'Mine now'])->assertNotFound();
        $this->deleteJson($this->url($other))->assertNotFound();

        $this->assertSame('Theirs', $other->fresh()->title);
    }

    // Create

    public function test_it_creates_an_event_and_audits_it(): void
    {
        $admin = $this->actingAsAdmin();

        $response = $this->postJson($this->url(), $this->payload([
            'format' => 'hybrid',
            'meeting_url' => 'https://meet.example.com/abc',
            'starts_at' => '2027-01-15T21:00:00+11:00',
            'ends_at' => '2027-01-15T21:45:00.000+11:00',
        ]))->assertCreated();

        $event = OrganizationEvent::query()->sole();
        $response->assertJsonPath('data.id', $event->id)
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.category', 'wellbeing')
            ->assertJsonPath('data.capacity', null)
            ->assertJsonPath('data.starts_at', '2027-01-15T10:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2027-01-15T10:45:00.000000Z')
            ->assertJsonPath('data.created_by.id', $admin->id);

        $this->assertSame($this->organization->id, $event->organization_id);
        $this->assertDatabaseHas('organization_events', ['id' => $event->id, 'starts_at' => '2027-01-15 10:00:00']);

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_EVENT_CREATED)->sole();
        $this->assertSame('organization_event', $log->target_type);
        $this->assertSame((string) $event->id, $log->target_id);
        $this->assertSame($admin->id, $log->actor_user_id);
        $this->assertSame(['title' => $event->title], $log->metadata);
    }

    public function test_read_only_fields_are_ignored_and_the_unused_place_is_cleared(): void
    {
        $admin = $this->actingAsAdmin();

        $this->postJson($this->url(), $this->payload([
            'format' => 'online',
            'location' => 'Should be dropped',
            'meeting_url' => 'https://meet.example.com/abc',
            'id' => 555,
            'image_url' => 'https://example.com/x.png',
            'image_path' => 'x.png',
            'registered_count' => 9,
            'created_by' => 1,
        ]))
            ->assertCreated()
            ->assertJsonPath('data.location', null)
            ->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.registered_count', 0)
            ->assertJsonPath('data.created_by.id', $admin->id);

        $this->assertNotSame(555, OrganizationEvent::query()->sole()->id);
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_input_is_rejected(array $overrides, string $field): void
    {
        $this->actingAsAdmin();

        $this->postJson($this->url(), $this->payload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, OrganizationEvent::query()->count());
        $this->assertSame([], $this->auditedActions());
    }

    public static function invalidPayloads(): array
    {
        return [
            'no title' => [['title' => null], 'title'],
            'short title' => [['title' => 'ab'], 'title'],
            'long title' => [['title' => str_repeat('a', 121)], 'title'],
            'no description' => [['description' => ''], 'description'],
            'long description' => [['description' => str_repeat('a', 5001)], 'description'],
            'unknown category' => [['category' => 'party'], 'category'],
            'unknown format' => [['format' => 'phone'], 'format'],
            'in person without location' => [['location' => null], 'location'],
            'online without link' => [['format' => 'online'], 'meeting_url'],
            'hybrid without link' => [['format' => 'hybrid'], 'meeting_url'],
            'http link' => [['format' => 'online', 'meeting_url' => 'http://meet.example.com'], 'meeting_url'],
            'date without timezone' => [['starts_at' => '2027-01-15T10:00:00'], 'starts_at'],
            'relative date' => [['starts_at' => 'tomorrow'], 'starts_at'],
            'start in the past' => [['starts_at' => '2026-11-30T10:00:00Z'], 'starts_at'],
            'end before start' => [['ends_at' => '2027-01-15T09:00:00Z'], 'ends_at'],
            'end equals start' => [['ends_at' => '2027-01-15T10:00:00Z'], 'ends_at'],
            'zero capacity' => [['capacity' => 0], 'capacity'],
            'capacity too high' => [['capacity' => 10001], 'capacity'],
            'no status' => [['status' => null], 'status'],
            'created cancelled' => [['status' => 'cancelled'], 'status'],
        ];
    }

    // Edit

    public function test_it_updates_only_the_fields_sent(): void
    {
        $event = $this->makeEvent(['title' => 'Old title', 'description' => 'Keep me']);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['title' => 'New title'])
            ->assertOk()
            ->assertJsonPath('data.title', 'New title')
            ->assertJsonPath('data.description', 'Keep me');

        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_EVENT_UPDATED)->sole();
        $this->assertSame(['title' => 'New title', 'changed' => ['title']], $log->metadata);
    }

    public function test_an_edit_that_changes_nothing_is_not_audited(): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['title' => $event->title])->assertOk();
        $this->patchJson($this->url($event), [])->assertOk();

        $this->assertSame([], $this->auditedActions());
    }

    public function test_format_rules_apply_to_the_resulting_record(): void
    {
        $event = $this->makeEvent();
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['format' => 'hybrid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('meeting_url');
        $this->patchJson($this->url($event), ['location' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

        $this->patchJson($this->url($event), ['format' => 'online', 'meeting_url' => 'https://meet.example.com/abc'])
            ->assertOk()
            ->assertJsonPath('data.location', null);
    }

    public function test_an_unchanged_past_start_is_accepted_but_a_new_one_is_not(): void
    {
        $event = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['title' => 'Still running', 'starts_at' => '2026-12-01T08:00:00Z'])->assertOk();
        $this->patchJson($this->url($event), ['starts_at' => '2026-12-01T08:30:00Z'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_at');
        $this->patchJson($this->url($event), ['ends_at' => '2026-12-01T07:00:00Z'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_at');
    }

    public function test_an_ended_event_cannot_be_edited(): void
    {
        $event = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['title' => 'Too late'])
            ->assertConflict()
            ->assertExactJson(['message' => 'This event has ended and can no longer be edited.']);
    }

    public function test_a_running_event_can_be_ended_early_and_is_then_locked(): void
    {
        $event = $this->makeEvent(['title' => 'Running now', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->actingAsAdmin();

        // After the start (08:00) and before now (09:00).
        $this->patchJson($this->url($event), ['ends_at' => '2026-12-01T08:30:00Z'])
            ->assertOk()
            ->assertJsonPath('data.ends_at', '2026-12-01T08:30:00.000000Z');

        $this->patchJson($this->url($event), ['title' => 'Too late'])
            ->assertConflict()
            ->assertExactJson(['message' => 'This event has ended and can no longer be edited.']);

        $this->assertSame('Running now', $event->fresh()->title);
        $this->assertSame([AuditAction::ORGANIZATION_EVENT_UPDATED], $this->auditedActions());
    }

    #[DataProvider('statusChanges')]
    public function test_status_changes(string $from, string $to, int $status, ?AuditAction $audited): void
    {
        $event = $this->makeEvent(['status' => $from]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['status' => $to])->assertStatus($status);

        $this->assertSame($status === 200 ? $to : $from, $event->fresh()->status->value);
        $this->assertSame($audited ? [$audited] : [], $this->auditedActions());
    }

    public static function statusChanges(): array
    {
        $updated = AuditAction::ORGANIZATION_EVENT_UPDATED;
        $cancelled = AuditAction::ORGANIZATION_EVENT_CANCELLED;

        return [
            'draft stays' => ['draft', 'draft', 200, null],
            'draft to published' => ['draft', 'published', 200, $updated],
            'draft to cancelled' => ['draft', 'cancelled', 200, $cancelled],
            'published to draft' => ['published', 'draft', 409, null],
            'published stays' => ['published', 'published', 200, null],
            'published to cancelled' => ['published', 'cancelled', 200, $cancelled],
            'cancelled to draft' => ['cancelled', 'draft', 409, null],
            'cancelled to published' => ['cancelled', 'published', 409, null],
            'cancelled stays' => ['cancelled', 'cancelled', 200, null],
        ];
    }

    public function test_a_cancelled_event_can_still_be_edited(): void
    {
        $event = $this->makeEvent(['status' => 'cancelled']);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['description' => 'Cancelled due to weather'])->assertOk();

        $this->assertSame([AuditAction::ORGANIZATION_EVENT_UPDATED], $this->auditedActions());
    }

    public function test_a_draft_with_a_passed_start_cannot_be_published(): void
    {
        $event = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->actingAsAdmin();

        $this->patchJson($this->url($event), ['status' => 'published'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame('draft', $event->fresh()->status->value);
    }

    // Delete

    #[DataProvider('deletableEvents')]
    public function test_it_deletes_an_event_and_audits_it(string $state): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->{$state}()->create();
        $this->actingAsAdmin();

        $this->deleteJson($this->url($event))->assertNoContent();

        $this->assertModelMissing($event);
        $log = OrganizationAuditLog::query()->where('action', AuditAction::ORGANIZATION_EVENT_DELETED)->sole();
        $this->assertSame(['title' => $event->title], $log->metadata);
    }

    public static function deletableEvents(): array
    {
        return [
            'published' => ['published'],
            'cancelled' => ['cancelled'],
            'ended' => ['past'],
        ];
    }

    // Helpers

    private function url(?OrganizationEvent $event = null): string
    {
        return "/api/v1/organizations/{$this->organization->id}/events".($event ? "/{$event->id}" : '');
    }

    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Mental health awareness talk',
            'description' => 'A 45 minute talk with time for questions.',
            'category' => 'wellbeing',
            'format' => 'in_person',
            'location' => 'Main office, room 3',
            'meeting_url' => null,
            'starts_at' => '2027-01-15T10:00:00Z',
            'ends_at' => '2027-01-15T10:45:00Z',
            'capacity' => null,
            'status' => 'published',
            ...$overrides,
        ];
    }

    private function makeEvent(array $attributes = []): OrganizationEvent
    {
        return OrganizationEvent::factory()->for($this->organization)->create($attributes);
    }

    private function actingAsAdmin(): \App\Models\User
    {
        $admin = $this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN);
        $this->actingAsDashboard($admin);

        return $admin;
    }

    /** @return list<AuditAction> Event audit entries, oldest first. */
    private function auditedActions(): array
    {
        return OrganizationAuditLog::query()
            ->where('target_type', 'organization_event')
            ->orderBy('id')
            ->get()
            ->pluck('action')
            ->all();
    }
}
