<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * The Organization Hub's original event contract must keep working now that events and the full events API
 * share one model and one table: same permissions, string IDs, list shape, delete response and Hub payload.
 */
class OrganizationEventHubCompatibilityTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        $this->organization = Organization::factory()->create();
    }

    public function test_the_original_minimal_create_payload_still_works_with_safe_defaults(): void
    {
        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN));

        $response = $this->postJson($this->url(), [
            'title' => 'Mindful Monday Workshop',
            'location' => 'Level 4 Boardroom',
            'meeting_url' => 'https://meet.example.com/mindful',
            'starts_at' => now()->addDays(2)->toISOString(),
        ])->assertCreated();

        $event = OrganizationEvent::query()->sole();
        $response->assertJsonPath('data.id', (string) $event->id)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.rsvp_count', 0)
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.format', 'hybrid')
            ->assertJsonPath('data.category', 'other')
            ->assertJsonPath('data.description', null);

        $this->assertSame($event->starts_at->addHour()->toIso8601String(), $event->ends_at->toIso8601String());
    }

    public function test_the_original_permissions_apply_and_are_checked_before_validation(): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->create();

        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_ANALYST));

        // view lets an analyst read; updateSettings is needed to write, and it is checked before the body.
        $this->getJson($this->url())->assertOk();
        $this->postJson($this->url(), [])->assertForbidden();
        $this->patchJson($this->url($event), ['title' => 'x'])->assertForbidden();
        $this->deleteJson($this->url($event))->assertForbidden();
    }

    public function test_put_and_patch_both_update_and_the_original_fields_can_be_changed(): void
    {
        $event = OrganizationEvent::factory()->for($this->organization)->create();
        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_OWNER));

        $this->putJson($this->url($event), ['title' => 'Via PUT', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.title', 'Via PUT')
            ->assertJsonPath('data.is_active', false);
        $this->patchJson($this->url($event), ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_members_see_only_active_published_events_with_the_original_payload(): void
    {
        $visible = $this->event(['title' => 'Visible']);
        $this->event(['title' => 'Switched off', 'is_active' => false]);
        $this->event(['title' => 'Draft', 'status' => 'draft']);
        $this->event(['title' => 'Cancelled', 'status' => 'cancelled']);
        $member = $this->makeMember();

        Sanctum::actingAs($member);
        $events = $this->getJson('/api/v1/organization/hub')->assertOk()->json('data.events');

        $this->assertCount(1, $events);
        // The mobile payload is exactly what it was before events gained their newer fields.
        $this->assertSame([
            'id', 'organization_id', 'title', 'description', 'location', 'meeting_url', 'starts_at', 'ends_at',
            'is_active', 'created_at', 'is_rsvped',
        ], array_keys($events[0]));
        $this->assertSame((string) $visible->id, $events[0]['id']);
    }

    public function test_rsvp_works_only_for_visible_events_and_feeds_the_registered_count(): void
    {
        $visible = $this->event();
        $draft = $this->event(['status' => 'draft']);
        $member = $this->makeMember();

        Sanctum::actingAs($member);
        $this->postJson("/api/v1/organization/events/{$visible->id}/rsvp")->assertOk()->assertJsonPath('is_rsvped', true);
        $this->postJson("/api/v1/organization/events/{$draft->id}/rsvp")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN));

        $this->getJson($this->url($visible))->assertJsonPath('data.registered_count', 1)->assertJsonPath('data.rsvp_count', 1);
        $this->patchJson($this->url($visible), ['capacity' => 5])->assertOk();

        // Capacity cannot drop below the RSVPs already taken.
        $visible->toggleRsvpFor($this->makeUser()->id);
        $this->patchJson($this->url($visible), ['capacity' => 1])->assertUnprocessable()->assertJsonValidationErrors('capacity');
    }

    public function test_deleting_an_event_removes_its_rsvps_and_returns_the_original_message(): void
    {
        $event = $this->event();
        $event->toggleRsvpFor($this->makeUser()->id);
        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_ADMIN));

        $this->deleteJson($this->url($event))->assertOk()->assertExactJson(['message' => 'Event deleted.']);

        $this->assertSame(0, DB::table('organization_event_rsvps')->count());
    }

    public function test_the_migration_keeps_existing_rows_and_rsvps_and_fills_the_new_columns(): void
    {
        $migration = require base_path('app/Organization/Database/Migrations/2026_12_01_000001_extend_organization_events_table.php');
        $migration->down();

        $row = fn (array $values) => DB::table('organization_events')->insertGetId([
            'organization_id' => $this->organization->id,
            'title' => 'Old event',
            'starts_at' => '2026-12-10 10:00:00',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
            ...$values,
        ]);

        $both = $row(['location' => 'Room 1', 'meeting_url' => 'https://meet.example.com/a', 'ends_at' => '2026-12-10 12:00:00']);
        $online = $row(['meeting_url' => 'https://meet.example.com/b']);
        $place = $row(['location' => 'Room 2', 'ends_at' => '2026-12-10 11:00:00']);
        $none = $row(['is_active' => false]);
        DB::table('organization_event_rsvps')->insert(['event_id' => $both, 'user_id' => $this->makeUser()->id, 'created_at' => now()]);

        $migration->up();

        $rows = DB::table('organization_events')->get()->keyBy('id');
        $this->assertSame('hybrid', $rows[$both]->format);
        $this->assertSame('online', $rows[$online]->format);
        $this->assertSame('in_person', $rows[$place]->format);
        $this->assertSame('in_person', $rows[$none]->format);

        // Existing Hub data is not changed: a missing end stays missing, and an end that was set stays as it was.
        $this->assertNull($rows[$online]->ends_at);
        $this->assertNull($rows[$none]->ends_at);
        $this->assertSame('2026-12-10 12:00:00', $rows[$both]->ends_at);
        $this->assertSame('2026-12-10 11:00:00', $rows[$place]->ends_at);

        foreach ($rows as $stored) {
            $this->assertSame('published', $stored->status);
            $this->assertSame('other', $stored->category);
        }

        // The switch stays as it was, and the RSVP survives.
        $this->assertFalse((bool) $rows[$none]->is_active);
        $this->assertSame(1, DB::table('organization_event_rsvps')->where('event_id', $both)->count());
        $this->assertSame(1, OrganizationEvent::query()->findOrFail($both)->registeredCount());
    }

    private function url(?OrganizationEvent $event = null): string
    {
        return "/api/v1/organizations/{$this->organization->id}/events".($event ? "/{$event->id}" : '');
    }

    private function event(array $attributes = []): OrganizationEvent
    {
        return OrganizationEvent::factory()->for($this->organization)->published()->create([
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
            ...$attributes,
        ]);
    }

    private function makeMember(): \App\Models\User
    {
        $member = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $this->organization->id,
            'user_id' => $member->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        return $member;
    }
}
