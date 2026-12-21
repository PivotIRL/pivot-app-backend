<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationWorkshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * Members (an active membership, no administrative role) have read-only dashboard access to events and
 * workshops: the list and show routes only, without drafts, hidden events or creator details.
 */
class OrganizationMemberReadOnlyAccessTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const NO_ACCESS = 'You do not have access to this organization.';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
    }

    // --- Events ---

    public function test_a_member_lists_published_and_cancelled_events_without_drafts_hidden_events_or_creator(): void
    {
        $published = $this->event(['status' => 'published']);
        $cancelled = $this->event(['status' => 'cancelled', 'starts_at' => now()->addWeeks(2), 'ends_at' => now()->addWeeks(2)->addHour()]);
        $this->event(['status' => 'draft']);
        $this->event(['status' => 'published', 'is_active' => false]);
        $this->actingAsMember();

        $response = $this->getJson($this->url('events'))->assertOk();

        $this->assertSame([(string) $published->id, (string) $cancelled->id], $response->json('data.*.id'));
        foreach ($response->json('data') as $event) {
            $this->assertArrayNotHasKey('created_by', $event);
        }
    }

    public function test_a_member_asking_for_drafts_gets_none(): void
    {
        $this->event(['status' => 'draft']);
        $this->actingAsMember();

        $this->getJson($this->url('events?status=draft'))->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_a_member_sees_a_published_event_without_its_creator(): void
    {
        $event = $this->event(['status' => 'published']);
        $this->actingAsMember();

        $data = $this->getJson($this->url("events/{$event->id}"))->assertOk()->json('data');

        $this->assertSame((string) $event->id, $data['id']);
        $this->assertSame('published', $data['status']);
        $this->assertArrayNotHasKey('created_by', $data);
    }

    #[DataProvider('eventsHiddenFromMembers')]
    public function test_a_hidden_event_answers_like_a_missing_one(array $attributes): void
    {
        $event = $this->event($attributes);
        $this->actingAsMember();

        $this->getJson($this->url("events/{$event->id}"))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Event not found.']);
    }

    public static function eventsHiddenFromMembers(): array
    {
        return [
            'draft' => [['status' => 'draft']],
            'hidden from the Hub' => [['status' => 'published', 'is_active' => false]],
        ];
    }

    // --- Workshops ---

    public function test_a_member_lists_workshops_without_drafts_or_creator(): void
    {
        $published = $this->workshop(['status' => 'published']);
        $cancelled = $this->workshop(['status' => 'cancelled', 'starts_at' => now()->addWeeks(2), 'ends_at' => now()->addWeeks(2)->addHour()]);
        $this->workshop(['status' => 'draft']);
        $this->actingAsMember();

        $response = $this->getJson($this->url('workshops'))->assertOk();

        $this->assertEqualsCanonicalizing([$published->id, $cancelled->id], $response->json('data.*.id'));
        $this->assertSame(2, $response->json('meta.total'));
        foreach ($response->json('data') as $workshop) {
            $this->assertArrayNotHasKey('created_by', $workshop);
            $this->assertArrayHasKey('facilitator_name', $workshop);
        }

        $this->getJson($this->url('workshops?status=draft'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_member_sees_a_published_workshop_but_not_a_draft(): void
    {
        $published = $this->workshop(['status' => 'published']);
        $draft = $this->workshop(['status' => 'draft']);
        $this->actingAsMember();

        $data = $this->getJson($this->url("workshops/{$published->id}"))->assertOk()->json('data');
        $this->assertSame($published->id, $data['id']);
        $this->assertArrayNotHasKey('created_by', $data);

        $this->getJson($this->url("workshops/{$draft->id}"))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Workshop not found.']);
    }

    // --- Read only ---

    #[DataProvider('writeRequests')]
    public function test_a_member_cannot_change_events_or_workshops(string $method, string $path): void
    {
        $event = $this->event(['status' => 'published']);
        $workshop = $this->workshop(['status' => 'published']);
        $member = $this->actingAsMember();
        $path = str_replace(['{event}', '{workshop}'], [$event->id, $workshop->id], $path);

        $this->json($method, $this->url($path), ['title' => 'Changed', 'status' => 'cancelled'])
            ->assertForbidden()
            ->assertExactJson(['message' => self::NO_ACCESS]);

        $this->assertSame($event->title, $event->fresh()->title);
        $this->assertSame($workshop->title, $workshop->fresh()->title);
        $this->assertDatabaseHas('organization_audit_logs', [
            'action' => AuditAction::TENANT_ACCESS_DENIED->value,
            'actor_user_id' => $member->id,
        ]);
    }

    public static function writeRequests(): array
    {
        return [
            'create event' => ['POST', 'events'],
            'update event (PUT)' => ['PUT', 'events/{event}'],
            'update event (PATCH)' => ['PATCH', 'events/{event}'],
            'delete event' => ['DELETE', 'events/{event}'],
            'event image' => ['POST', 'events/{event}/image'],
            'create workshop' => ['POST', 'workshops'],
            'update workshop' => ['PATCH', 'workshops/{workshop}'],
            'delete workshop' => ['DELETE', 'workshops/{workshop}'],
            'workshop image' => ['POST', 'workshops/{workshop}/image'],
        ];
    }

    #[DataProvider('otherDashboardRoutes')]
    public function test_a_member_cannot_use_any_other_organization_route(string $method, string $path): void
    {
        $this->actingAsMember();

        $this->json($method, $this->url($path))
            ->assertForbidden()
            ->assertExactJson(['message' => self::NO_ACCESS]);
    }

    public static function otherDashboardRoutes(): array
    {
        return [
            'organization' => ['GET', ''],
            'contracts' => ['GET', 'contracts'],
            'domains' => ['GET', 'domains'],
            'redemption codes' => ['GET', 'redemption-codes'],
            'members' => ['GET', 'members'],
            'invitations' => ['GET', 'invitations'],
            'invite' => ['POST', 'invitations'],
            'roles' => ['GET', 'roles'],
            'audit logs' => ['GET', 'audit-logs'],
            'report export' => ['GET', 'reports/export'],
            'baseline create' => ['POST', 'reports/baseline'],
            'suspend' => ['POST', 'suspend'],
        ];
    }

    // --- Who gets member access ---

    public function test_a_member_of_another_organization_is_told_it_does_not_exist(): void
    {
        $this->actingAsDashboard($this->makeMember(Organization::factory()->create()));

        foreach (['events', 'workshops'] as $path) {
            $this->getJson($this->url($path))
                ->assertNotFound()
                ->assertExactJson(['message' => 'Organization not found.']);
        }
    }

    public function test_a_suspended_member_is_refused(): void
    {
        $member = $this->makeMember($this->organization);
        $member->organizationMemberships()->update(['status' => MembershipStatus::SUSPENDED]);
        $this->actingAsDashboard($member);

        $this->getJson($this->url('events'))
            ->assertForbidden()
            ->assertExactJson(['message' => 'You do not have access to the Organization Dashboard.']);
    }

    public function test_a_member_of_a_suspended_organization_is_refused(): void
    {
        $organization = Organization::factory()->suspended()->create();
        $this->actingAsDashboard($this->makeMember($organization));

        $this->getJson("/api/v1/organizations/{$organization->id}/events")
            ->assertForbidden()
            ->assertExactJson(['message' => 'You do not have access to the Organization Dashboard.']);
    }

    // --- Everyone else is unchanged ---

    #[DataProvider('administrators')]
    public function test_administrators_still_see_drafts_and_creators(?OrganizationRole $orgRole, ?PivotRole $pivotRole, bool $seesWorkshops): void
    {
        $this->event(['status' => 'draft']);
        $this->workshop(['status' => 'draft']);
        $this->actingAsDashboard($pivotRole
            ? $this->makeStaff($pivotRole)
            : $this->makeOrgUser($this->organization, $orgRole));

        $events = $this->getJson($this->url('events'))->assertOk()->json('data');
        $this->assertCount(1, $events);
        $this->assertSame('draft', $events[0]['status']);
        $this->assertArrayHasKey('created_by', $events[0]);

        $workshops = $this->getJson($this->url('workshops'));

        if (! $seesWorkshops) {
            $workshops->assertForbidden();

            return;
        }

        $this->assertSame('draft', $workshops->assertOk()->json('data.0.status'));
        $this->assertArrayHasKey('created_by', $workshops->json('data.0'));
    }

    public function test_an_analyst_gets_the_published_only_workshop_list(): void
    {
        $this->workshop(['status' => 'draft']);
        $published = $this->workshop(['status' => 'published']);
        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_ANALYST));

        $rows = $this->getJson($this->url('workshops'))->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($published->id, (int) $rows[0]['id']);
        $this->assertArrayNotHasKey('created_by', $rows[0]);
    }

    public static function administrators(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, null, true],
            'admin' => [OrganizationRole::ORG_ADMIN, null, true],
            'super admin' => [null, PivotRole::PIVOT_SUPER_ADMIN, true],
            'support' => [null, PivotRole::PIVOT_SUPPORT, true],
        ];
    }

    public function test_an_analyst_with_a_member_assignment_keeps_the_analyst_permissions_only(): void
    {
        $analyst = $this->makeOrgUser($this->organization, OrganizationRole::ORG_ANALYST);
        $this->grantRole($analyst, $this->organization, OrganizationRole::ORG_MEMBER);
        $this->actingAsDashboard($analyst);

        $workshop = $this->workshop(['status' => 'published']);
        $this->getJson($this->url('workshops'))->assertOk();
        $this->deleteJson($this->url("workshops/{$workshop->id}"))->assertForbidden();
    }

    // --- Reports (read only) ---

    public function test_a_member_reads_every_report_section_but_cannot_export_or_change_baselines(): void
    {
        $this->organization->forceFill(['package_code' => \App\Organization\Enums\Package::PREMIUM])->save();
        $this->actingAsMember();

        foreach (['summary', 'engagement', 'productivity', 'challenges', 'wellbeing', 'baseline'] as $section) {
            $this->getJson($this->url("reports/{$section}?range=7d"))->assertOk()->assertJsonStructure(['data']);
        }

        $this->getJson($this->url('reports/export'))->assertForbidden();
        $this->postJson($this->url('reports/baseline'), [])->assertForbidden();
    }

    public function test_a_member_cannot_read_another_organizations_reports(): void
    {
        $this->actingAsMember();
        $other = Organization::factory()->create();

        $this->getJson("/api/v1/organizations/{$other->id}/reports/summary")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Organization not found.']);
    }

    public function test_a_member_report_response_holds_no_individual_data(): void
    {
        $this->actingAsMember();

        $body = $this->getJson($this->url('reports/summary?range=7d'))->assertOk()->getContent();
        foreach (['member_fingerprint', 'user_id', 'email', 'fingerprint'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }
    }

    // --- Helpers ---

    private function actingAsMember(): \App\Models\User
    {
        $member = $this->makeMember($this->organization);
        $this->actingAsDashboard($member);

        return $member;
    }

    private function url(string $path): string
    {
        return rtrim("/api/v1/organizations/{$this->organization->id}/{$path}", '/');
    }

    private function event(array $attributes): OrganizationEvent
    {
        return OrganizationEvent::factory()->for($this->organization)->create($attributes);
    }

    private function workshop(array $attributes): OrganizationWorkshop
    {
        return OrganizationWorkshop::factory()->for($this->organization)->create($attributes);
    }
}
