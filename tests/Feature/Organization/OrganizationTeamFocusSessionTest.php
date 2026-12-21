<?php

namespace Tests\Feature\Organization;

use App\Models\Activity;
use App\Models\FocusSessionLogs;
use App\Models\Hobby;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Enums\TeamFocusDndMode;
use App\Organization\Enums\TeamFocusParticipantRole;
use App\Organization\Enums\TeamFocusParticipantStatus;
use App\Organization\Enums\TeamFocusPhase;
use App\Organization\Enums\TeamFocusSessionStatus;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Events\TeamFocusParticipantUpdated;
use App\Organization\Events\TeamFocusPhaseChanged;
use App\Organization\Events\TeamFocusSessionCancelled;
use App\Organization\Events\TeamFocusSessionCompleted;
use App\Organization\Events\TeamFocusSessionStarted;
use App\Organization\Events\TeamFocusUrgentContactUpdated;
use App\Organization\Jobs\AdvanceTeamFocusSessionJob;
use App\Organization\Jobs\SendTeamFocusNotificationJob;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamFocusParticipant;
use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationTeamFocusService;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationTeamFocusSessionTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private function createActiveOrg(): Organization
    {
        return Organization::factory()->create([
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(6),
        ]);
    }

    private function createActiveMember(Organization $org): \App\Models\User
    {
        $user = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        return $user;
    }

    private function createFocusActivity(int $durationMinutes = 15, string $title = 'Mindful Tea Walk'): Activity
    {
        $hobby = Hobby::query()->create([
            'name' => 'Mindfulness '.uniqid(),
            'active' => true,
        ]);

        return Activity::query()->create([
            'hobby_id' => $hobby->id,
            'activity_title' => $title,
            'description' => 'Step away from screens for a calm tea walk.',
            'instruction' => 'Brew tea and walk outside for 15 minutes without your phone.',
            'duration_minutes' => (string) $durationMinutes,
            'tier' => '1',
            'social_type' => 'Group',
            'energy_level' => 'Low',
        ]);
    }

    public function test_org_admin_can_create_team_and_assign_leader_and_members_with_tenant_isolation(): void
    {
        $org = $this->createActiveOrg();
        $otherOrg = $this->createActiveOrg();

        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $member = $this->createActiveMember($org);
        $outsider = $this->createActiveMember($otherOrg);

        $this->actingAsDashboard($admin);

        // Cannot add a user from another organization.
        $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Engineering',
            'members' => [
                ['user_id' => $outsider->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertUnprocessable();

        // Create team with leader and member.
        $res = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Product Engineering',
            'description' => 'Core product squad',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $member->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated();

        $teamId = $res->json('data.id');
        $this->assertSame('Product Engineering', $res->json('data.name'));
        $this->assertSame(2, $res->json('data.member_count'));
        $this->assertSame($leader->id, $res->json('data.leaders.0.user_id'));

        // Promote member to leader and back.
        $this->patchJson("/api/v1/organizations/{$org->id}/teams/{$teamId}/members/{$member->id}", [
            'role' => TeamMemberRole::LEADER->value,
        ])->assertOk();
        $this->assertCount(2, $this->getJson("/api/v1/organizations/{$org->id}/teams/{$teamId}")->json('data.leaders'));

        // Outsider from other org cannot view this team on mobile.
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/organization/teams/{$teamId}")->assertNotFound();
    }

    public function test_team_leader_full_focus_session_lifecycle_sync_and_urgent_contact(): void
    {
        Event::fake([
            TeamFocusSessionStarted::class,
            TeamFocusPhaseChanged::class,
            TeamFocusParticipantUpdated::class,
            TeamFocusUrgentContactUpdated::class,
            TeamFocusSessionCompleted::class,
        ]);
        Queue::fake();

        $startTime = Carbon::parse('2026-12-10 09:00:00', 'UTC');
        Carbon::setTestNow($startTime);

        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $memberA = $this->createActiveMember($org);
        $urgentMember = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(15, 'Team Stretch & Coffee');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Design Team',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $memberA->id, 'role' => TeamMemberRole::MEMBER->value],
                ['user_id' => $urgentMember->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        // Regular member cannot start a Team Focus Session.
        Sanctum::actingAs($memberA);
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $urgentMember->id,
            'participant_user_ids' => [$leader->id, $memberA->id, $urgentMember->id],
        ])->assertForbidden();

        // Access endpoint exposes is_team_leader for leader.
        Sanctum::actingAs($leader);
        $this->getJson('/api/v1/access')
            ->assertOk()
            ->assertJsonPath('organization.is_team_leader', true);

        // Activity duration outside 15-20 min is rejected.
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_duration_minutes' => 10,
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $urgentMember->id,
            'participant_user_ids' => [$leader->id, $memberA->id, $urgentMember->id],
        ])->assertUnprocessable();

        // Team Leader starts focus session (default 45m focus, 18m IRL activity).
        $createRes = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'title' => 'Sprint Deep Work',
            'activity_duration_minutes' => 18,
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $urgentMember->id,
            'participant_user_ids' => [$leader->id, $memberA->id, $urgentMember->id],
        ])->assertCreated();

        $sessionId = $createRes->json('data.id');
        $this->assertSame(45, $createRes->json('data.focus_duration_minutes'));
        $this->assertSame(18, $createRes->json('data.activity_duration_minutes'));
        $this->assertSame(TeamFocusPhase::FOCUS->value, $createRes->json('data.phase'));
        $this->assertSame(2700, $createRes->json('data.remaining_seconds'));
        $this->assertSame($urgentMember->id, $createRes->json('data.urgent_contact.user_id'));
        $this->assertSame('Handling Urgent Matters', $createRes->json('data.urgent_contact.badge'));

        Event::assertDispatched(TeamFocusSessionStarted::class);
        Queue::assertPushed(AdvanceTeamFocusSessionJob::class);
        Queue::assertPushed(SendTeamFocusNotificationJob::class, 2); // regular participants + urgent contact

        // Cannot start a second concurrent active session on the same team.
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $memberA->id,
            'participant_user_ids' => [$leader->id, $memberA->id],
        ])->assertStatus(409);

        // Team roster shows Urgent Contact badge live.
        $teamShow = $this->getJson("/api/v1/organization/teams/{$teamId}")->assertOk();
        $urgentRow = collect($teamShow->json('data.members'))->firstWhere('user_id', $urgentMember->id);
        $this->assertTrue($urgentRow['is_urgent_contact']);
        $this->assertSame('Handling Urgent Matters', $urgentRow['urgent_contact_badge']);

        // Regular participant joins and activates mobile DND.
        Sanctum::actingAs($memberA);
        $joinRes = $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/join", [
            'dnd_mode' => TeamFocusDndMode::AUTO_MOBILE->value,
        ])->assertOk();
        $this->assertTrue($joinRes->json('data.my_participant.notifications_silenced'));
        $this->assertSame(TeamFocusDndMode::AUTO_MOBILE->value, $joinRes->json('data.my_participant.dnd_mode'));
        $this->assertSame(TeamFocusParticipantStatus::ACTIVE->value, $joinRes->json('data.my_participant.status'));

        // Urgent Contact joins; notifications MUST stay exempt even if auto_mobile is sent.
        Sanctum::actingAs($urgentMember);
        $urgentJoinRes = $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/join", [
            'dnd_mode' => TeamFocusDndMode::AUTO_MOBILE->value,
        ])->assertOk();
        $this->assertFalse($urgentJoinRes->json('data.my_participant.notifications_silenced'));
        $this->assertSame(TeamFocusDndMode::EXEMPT_URGENT_CONTACT->value, $urgentJoinRes->json('data.my_participant.dnd_mode'));
        $this->assertTrue($urgentJoinRes->json('data.my_participant.is_urgent_contact'));

        // Simulate disconnect via stale heartbeat (>90s) and recovery via heartbeat.
        Carbon::setTestNow($startTime->copy()->addMinutes(5));
        $service = app(OrganizationTeamFocusService::class);
        $this->assertGreaterThanOrEqual(1, $service->sweepStaleParticipants());

        $disconnectedParticipant = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $sessionId)
            ->where('user_id', $memberA->id)
            ->first();
        $this->assertSame(TeamFocusParticipantStatus::DISCONNECTED, $disconnectedParticipant->status);

        Sanctum::actingAs($memberA);
        $recoverRes = $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/heartbeat", [
            'dnd_mode' => TeamFocusDndMode::AUTO_MOBILE->value,
        ])->assertOk();
        $this->assertSame(TeamFocusParticipantStatus::ACTIVE->value, $recoverRes->json('data.my_participant.status'));

        // Advance time 45 minutes -> transitions directly to Activity phase!
        Carbon::setTestNow($startTime->copy()->addMinutes(45));
        $activityRes = $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")->assertOk();
        $this->assertSame(TeamFocusPhase::ACTIVITY->value, $activityRes->json('data.phase'));
        $this->assertSame(TeamFocusSessionStatus::ACTIVE->value, $activityRes->json('data.status'));
        $this->assertSame(18 * 60, $activityRes->json('data.remaining_seconds'));
        Event::assertDispatched(TeamFocusPhaseChanged::class);

        // Advance time 18 more minutes -> transitions to Completed and writes focus_session_logs!
        Carbon::setTestNow($startTime->copy()->addMinutes(63));
        $completedRes = $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")->assertOk();
        $this->assertSame(TeamFocusPhase::COMPLETED->value, $completedRes->json('data.phase'));
        $this->assertSame(TeamFocusSessionStatus::COMPLETED->value, $completedRes->json('data.status'));
        $this->assertSame(0, $completedRes->json('data.remaining_seconds'));
        Event::assertDispatched(TeamFocusSessionCompleted::class);

        // Focus session logs created for all 3 participating members.
        $this->assertSame(3, FocusSessionLogs::query()->where('duration_minutes', 45)->where('completed', true)->count());

        Carbon::setTestNow();
    }

    public function test_leader_can_reassign_urgent_contact_and_cancel_session(): void
    {
        Event::fake([
            TeamFocusSessionStarted::class,
            TeamFocusUrgentContactUpdated::class,
            TeamFocusSessionCancelled::class,
        ]);
        Queue::fake();

        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $memberA = $this->createActiveMember($org);
        $memberB = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(20, 'Outdoor Breathing Break');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Operations',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $memberA->id, 'role' => TeamMemberRole::MEMBER->value],
                ['user_id' => $memberB->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($leader);
        $sessionId = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_duration_minutes' => 20,
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $memberA->id,
            'participant_user_ids' => [$leader->id, $memberA->id, $memberB->id],
        ])->assertCreated()->json('data.id');

        // Reassign Urgent Contact mid-session to memberB.
        $reassignRes = $this->patchJson("/api/v1/organization/focus-sessions/{$sessionId}/urgent-contact", [
            'urgent_contact_user_id' => $memberB->id,
        ])->assertOk();
        $this->assertSame($memberB->id, $reassignRes->json('data.urgent_contact.user_id'));
        Event::assertDispatched(TeamFocusUrgentContactUpdated::class);

        $participantB = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $sessionId)
            ->where('user_id', $memberB->id)
            ->first();
        $this->assertSame(TeamFocusParticipantRole::URGENT_CONTACT, $participantB->role);
        $this->assertSame(TeamFocusDndMode::EXEMPT_URGENT_CONTACT, $participantB->dnd_mode);

        // Cancel session.
        $cancelRes = $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/cancel", [
            'reason' => 'Client escalation',
        ])->assertOk();
        $this->assertSame(TeamFocusSessionStatus::CANCELLED->value, $cancelRes->json('data.status'));
        $this->assertSame('Client escalation', $cancelRes->json('data.cancellation_reason'));
        Event::assertDispatched(TeamFocusSessionCancelled::class);

        // Active session endpoint now returns null and a fresh session with a different Urgent Contact can start.
        $this->getJson('/api/v1/organization/focus-sessions/active')
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_duration_minutes' => 15,
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $leader->id,
            'participant_user_ids' => [$leader->id, $memberA->id],
        ])->assertCreated()
            ->assertJsonPath('data.urgent_contact.user_id', $leader->id);
    }

    public function test_dashboard_and_mobile_focus_activities_browser_filters_by_duration(): void
    {
        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $member = $this->createActiveMember($org);

        $inRange = $this->createFocusActivity(15, 'Desk Yoga Reset');
        $outOfRange = $this->createFocusActivity(45, 'Long Trail Hike');

        $this->actingAsDashboard($admin);
        $dashRes = $this->getJson("/api/v1/organizations/{$org->id}/focus-activities?search=Reset")
            ->assertOk();
        $this->assertContains($inRange->id, $dashRes->json('data.*.id'));
        $this->assertNotContains($outOfRange->id, $dashRes->json('data.*.id'));

        Sanctum::actingAs($member);
        $mobileRes = $this->getJson('/api/v1/organization/focus-activities?include_all_durations=true')
            ->assertOk();
        $this->assertContains($inRange->id, $mobileRes->json('data.*.id'));
        $this->assertContains($outOfRange->id, $mobileRes->json('data.*.id'));
    }

    public function test_consumer_non_organization_login_is_blocked_from_all_team_focus_endpoints(): void
    {
        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $member = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(15, 'Walk');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Core Squad',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $member->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($leader);
        $sessionId = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $member->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertCreated()->json('data.id');

        // Regular consumer user with NO organization membership.
        $consumer = $this->makeUser();
        Sanctum::actingAs($consumer);

        $this->getJson('/api/v1/organization/teams')->assertForbidden();
        $this->getJson("/api/v1/organization/teams/{$teamId}")->assertForbidden();
        $this->getJson('/api/v1/organization/focus-activities')->assertForbidden();
        $this->getJson('/api/v1/organization/focus-sessions/active')->assertForbidden();
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")->assertForbidden();
        $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $member->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertForbidden();
        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/join")->assertForbidden();
        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/cancel")->assertForbidden();
    }

    public function test_focus_session_mutations_succeed_even_when_broadcaster_is_unreachable(): void
    {
        Queue::fake();

        $failingBroadcaster = \Mockery::mock(\Illuminate\Contracts\Broadcasting\Broadcaster::class);
        $failingBroadcaster->shouldReceive('broadcast')
            ->andThrow(new BroadcastException('Failed to connect to Reverb (ECONNREFUSED)'));

        $failingFactory = \Mockery::mock(BroadcastFactory::class);
        $failingFactory->shouldReceive('connection')->andReturn($failingBroadcaster);
        $failingFactory->shouldReceive('event')->andThrow(new BroadcastException('Failed to connect to Reverb (ECONNREFUSED)'));
        $failingFactory->shouldReceive('queue')->andThrow(new BroadcastException('Failed to connect to Reverb (ECONNREFUSED)'));
        $this->app->instance(BroadcastFactory::class, $failingFactory);
        $this->app->instance('Illuminate\Broadcasting\BroadcastManager', $failingFactory);

        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $member = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(15, 'Tea Break');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Resilient Squad',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $member->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($leader);
        $sessionId = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'title' => 'Offline Reverb Test',
            'focus_duration_minutes' => 15,
            'activity_duration_minutes' => 15,
            'activity_id' => $activity->id,
            'urgent_contact_user_id' => $member->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/heartbeat", [
            'dnd_mode' => TeamFocusDndMode::MANUAL_ACKNOWLEDGED->value,
        ])->assertOk()->assertJsonPath('data.my_participant.dnd_mode', TeamFocusDndMode::MANUAL_ACKNOWLEDGED->value);

        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/leave")
            ->assertOk()
            ->assertJsonPath('data.my_participant.status', TeamFocusParticipantStatus::LEFT->value);

        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/join")
            ->assertOk()
            ->assertJsonPath('data.my_participant.status', TeamFocusParticipantStatus::ACTIVE->value);

        $this->patchJson("/api/v1/organization/focus-sessions/{$sessionId}/urgent-contact", [
            'urgent_contact_user_id' => $leader->id,
        ])->assertOk()->assertJsonPath('data.urgent_contact.user_id', $leader->id);

        $this->postJson("/api/v1/organization/focus-sessions/{$sessionId}/cancel", [
            'reason' => 'Done testing',
        ])->assertOk()->assertJsonPath('data.status', TeamFocusSessionStatus::CANCELLED->value);
    }

    public function test_multiple_urgent_contacts_and_private_urgent_instructions_visibility(): void
    {
        Queue::fake();

        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $urgentA = $this->createActiveMember($org);
        $urgentB = $this->createActiveMember($org);
        $regular = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(15, 'Desk Stretch');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Support Squad',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $urgentA->id, 'role' => TeamMemberRole::MEMBER->value],
                ['user_id' => $urgentB->id, 'role' => TeamMemberRole::MEMBER->value],
                ['user_id' => $regular->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        // Start session with TWO Urgent Contacts and urgent matter instructions.
        Sanctum::actingAs($leader);
        $createRes = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'title' => 'Support Deep Work',
            'focus_duration_minutes' => 30,
            'activity_duration_minutes' => 15,
            'activity_id' => $activity->id,
            'urgent_contact_user_ids' => [$urgentA->id, $urgentB->id],
            'urgent_instructions' => 'Watch the VIP escalation phone line and page on-call if SLA < 15m.',
            'participant_user_ids' => [$leader->id, $urgentA->id, $urgentB->id, $regular->id],
        ])->assertCreated();

        $sessionId = $createRes->json('data.id');
        $this->assertCount(2, $createRes->json('data.urgent_contacts'));
        $this->assertEqualsCanonicalizing(
            [$urgentA->id, $urgentB->id],
            collect($createRes->json('data.urgent_contacts'))->pluck('user_id')->all(),
        );
        // Leader is NOT an Urgent Contact -> must NOT receive urgent_instructions in session response.
        $this->assertNull($createRes->json('data.urgent_instructions'));

        // Regular participant does NOT receive urgent_instructions.
        Sanctum::actingAs($regular);
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.urgent_instructions', null);

        // Both nominated Urgent Contacts DO receive urgent_instructions.
        Sanctum::actingAs($urgentA);
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.urgent_instructions', 'Watch the VIP escalation phone line and page on-call if SLA < 15m.');

        Sanctum::actingAs($urgentB);
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.urgent_instructions', 'Watch the VIP escalation phone line and page on-call if SLA < 15m.');

        // Start notifications: only urgent contacts receive urgent_instructions in push data.
        Queue::assertPushed(SendTeamFocusNotificationJob::class, function (SendTeamFocusNotificationJob $job) use ($urgentA, $urgentB) {
            return ($job->data['is_urgent_contact'] ?? null) === 'true'
                && ($job->data['urgent_instructions'] ?? null) === 'Watch the VIP escalation phone line and page on-call if SLA < 15m.'
                && collect($job->userIds)->sort()->values()->all() === collect([$urgentA->id, $urgentB->id])->sort()->values()->all();
        });
        Queue::assertPushed(SendTeamFocusNotificationJob::class, function (SendTeamFocusNotificationJob $job) use ($regular) {
            return ($job->data['is_urgent_contact'] ?? null) === 'false'
                && ! array_key_exists('urgent_instructions', $job->data)
                && $job->userIds === [$regular->id];
        });

        // Reassign mid-session to single member ($regular) with updated urgent instructions.
        Sanctum::actingAs($leader);
        $reassignRes = $this->patchJson("/api/v1/organization/focus-sessions/{$sessionId}/urgent-contact", [
            'urgent_contact_user_ids' => [$regular->id],
            'urgent_instructions' => 'Handle incoming client calls on ext 204.',
        ])->assertOk();
        $this->assertCount(1, $reassignRes->json('data.urgent_contacts'));
        $this->assertSame($regular->id, $reassignRes->json('data.urgent_contact.user_id'));
        $this->assertNull($reassignRes->json('data.urgent_instructions'));

        // Demoted urgentA no longer sees urgent_instructions.
        Sanctum::actingAs($urgentA);
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.urgent_instructions', null)
            ->assertJsonPath('data.my_participant.is_urgent_contact', false);

        // Newly assigned regular DOES see updated urgent_instructions.
        Sanctum::actingAs($regular);
        $this->getJson("/api/v1/organization/focus-sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.urgent_instructions', 'Handle incoming client calls on ext 204.')
            ->assertJsonPath('data.my_participant.is_urgent_contact', true);
    }

    public function test_focus_session_can_start_and_clear_with_no_urgent_contact(): void
    {
        Event::fake([
            TeamFocusSessionStarted::class,
            TeamFocusUrgentContactUpdated::class,
        ]);
        Queue::fake();

        $org = $this->createActiveOrg();
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $leader = $this->createActiveMember($org);
        $member = $this->createActiveMember($org);
        $activity = $this->createFocusActivity(15, 'Bake Cozy Oatmeal Cookies');

        $this->actingAsDashboard($admin);
        $teamId = $this->postJson("/api/v1/organizations/{$org->id}/teams", [
            'name' => 'Development',
            'members' => [
                ['user_id' => $leader->id, 'role' => TeamMemberRole::LEADER->value],
                ['user_id' => $member->id, 'role' => TeamMemberRole::MEMBER->value],
            ],
        ])->assertCreated()->json('data.id');

        // Start session from dashboard with empty urgent_contact_user_ids array (no urgent contact).
        $createRes = $this->postJson("/api/v1/organizations/{$org->id}/teams/{$teamId}/focus-sessions", [
            'title' => 'Development deep work',
            'focus_duration_minutes' => 30,
            'activity_duration_minutes' => 15,
            'activity_id' => $activity->id,
            'urgent_contact_user_ids' => [],
            'urgent_instructions' => null,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertCreated();

        $sessionId = $createRes->json('data.id');
        $this->assertNull($createRes->json('data.urgent_contact'));
        $this->assertSame([], $createRes->json('data.urgent_contacts'));
        $this->assertNull($createRes->json('data.urgent_instructions'));

        // Only regular participant notification job is pushed (no urgent contact notification).
        Queue::assertPushed(SendTeamFocusNotificationJob::class, 1);
        Queue::assertPushed(SendTeamFocusNotificationJob::class, function (SendTeamFocusNotificationJob $job) {
            return ($job->data['is_urgent_contact'] ?? null) === 'false';
        });

        // Assign an urgent contact mid-session, then clear all urgent contacts.
        $this->patchJson("/api/v1/organizations/{$org->id}/focus-sessions/{$sessionId}/urgent-contact", [
            'urgent_contact_user_ids' => [$member->id],
        ])->assertOk()
            ->assertJsonPath('data.urgent_contact.user_id', $member->id);

        $clearRes = $this->patchJson("/api/v1/organizations/{$org->id}/focus-sessions/{$sessionId}/urgent-contact", [
            'urgent_contact_user_ids' => [],
        ])->assertOk();

        $this->assertNull($clearRes->json('data.urgent_contact'));
        $this->assertSame([], $clearRes->json('data.urgent_contacts'));

        $memberParticipant = OrganizationTeamFocusParticipant::query()
            ->where('focus_session_id', $sessionId)
            ->where('user_id', $member->id)
            ->first();
        $this->assertSame(TeamFocusParticipantRole::PARTICIPANT, $memberParticipant->role);
        $this->assertSame(TeamFocusDndMode::PENDING, $memberParticipant->dnd_mode);

        // Cancel and start another session from mobile omitting urgent contact fields altogether.
        $this->postJson("/api/v1/organizations/{$org->id}/focus-sessions/{$sessionId}/cancel")->assertOk();

        Sanctum::actingAs($leader);
        $mobileRes = $this->postJson("/api/v1/organization/teams/{$teamId}/focus-sessions", [
            'activity_id' => $activity->id,
            'participant_user_ids' => [$leader->id, $member->id],
        ])->assertCreated();

        $this->assertNull($mobileRes->json('data.urgent_contact'));
        $this->assertSame([], $mobileRes->json('data.urgent_contacts'));
    }
}
