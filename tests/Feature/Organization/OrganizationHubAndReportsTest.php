<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDailyMetric;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationWorkshop;
use App\Organization\Services\OrganizationMetricsAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationHubAndReportsTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    public function test_org_admin_can_publish_notice_and_event_and_mobile_member_reads_hub(): void
    {
        $org = Organization::factory()->create([
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(6),
        ]);
        $admin = $this->makeOrgUser($org, OrganizationRole::ORG_ADMIN);
        $member = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $member->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        // Org Admin creates a pinned notice & upcoming event via dashboard token.
        $this->actingAsDashboard($admin);
        $noticeRes = $this->postJson("/api/v1/organizations/{$org->id}/notices", [
            'title' => 'Wellbeing Week',
            'body' => 'Join our daily focus sessions all week.',
            'is_pinned' => true,
        ])->assertCreated();
        $noticeId = $noticeRes->json('data.id');

        $eventRes = $this->postJson("/api/v1/organizations/{$org->id}/events", [
            'title' => 'Mindful Monday Workshop',
            'location' => 'Level 4 Boardroom',
            'meeting_url' => 'https://meet.example.com/mindful',
            'starts_at' => now()->addDays(2)->toISOString(),
        ])->assertCreated();
        $eventId = $eventRes->json('data.id');

        // Mobile member fetches hub, marks notice read, and RSVPs to event.
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/organization/hub')
            ->assertOk()
            ->assertJsonPath('data.notices.0.id', $noticeId)
            ->assertJsonPath('data.notices.0.is_read', false)
            ->assertJsonPath('data.events.0.id', $eventId)
            ->assertJsonPath('data.events.0.is_rsvped', false);

        $this->postJson("/api/v1/organization/notices/{$noticeId}/read")->assertOk();
        $this->postJson("/api/v1/organization/events/{$eventId}/rsvp")
            ->assertOk()
            ->assertJsonPath('is_rsvped', true);

        $this->getJson('/api/v1/organization/hub')
            ->assertOk()
            ->assertJsonPath('data.notices.0.is_read', true)
            ->assertJsonPath('data.events.0.is_rsvped', true);
    }

    public function test_mobile_member_reads_published_workshops_in_hub_and_workshops_endpoint(): void
    {
        $org = Organization::factory()->create([
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(6),
        ]);
        $member = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $member->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ]);

        $published = OrganizationWorkshop::factory()->for($org)->published()->create([
            'title' => 'Stress Reset Lab',
            'facilitator_name' => 'Afthal 123',
            'location' => 'Level 2 Training Room',
            'capacity' => 25,
            'image_path' => "organizations/{$org->id}/workshops/cover.jpg",
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);
        OrganizationWorkshop::factory()->for($org)->create([
            'title' => 'Hidden Draft Workshop',
            'status' => 'draft',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHour(),
        ]);
        OrganizationWorkshop::factory()->for($org)->create([
            'title' => 'Cancelled Workshop',
            'status' => 'cancelled',
            'starts_at' => now()->addDays(4),
            'ends_at' => now()->addDays(4)->addHour(),
        ]);

        Sanctum::actingAs($member);

        $hubRes = $this->getJson('/api/v1/organization/hub')->assertOk();
        $hubRes->assertJsonCount(1, 'data.workshops')
            ->assertJsonPath('data.workshops.0.id', (string) $published->id)
            ->assertJsonPath('data.workshops.0.title', 'Stress Reset Lab')
            ->assertJsonPath('data.workshops.0.facilitator_name', 'Afthal 123')
            ->assertJsonPath('data.workshops.0.capacity', 25);
        $this->assertStringContainsString(
            "organizations/{$org->id}/workshops/cover.jpg",
            (string) $hubRes->json('data.workshops.0.image_url')
        );

        $this->getJson('/api/v1/organization/workshops')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $published->id);
    }

    public function test_reports_enforce_k_anonymity_and_aggregate_daily_metrics(): void
    {
        $org = Organization::factory()->create([
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(30),
            'contract_end_at' => now()->addMonths(6),
            'reporting_config' => ['min_group_size' => 20, 'retention_months' => 18],
        ]);
        $analyst = $this->makeOrgUser($org, OrganizationRole::ORG_ANALYST);
        $member = $this->makeUser();
        OrganizationMembership::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $member->id,
            'status' => MembershipStatus::ACTIVE,
            'activated_at' => now()->subDays(5),
        ]);

        // Seed 1 day of raw telemetry from one member, below the distinct-person threshold.
        $day = now()->utc()->subDay();
        DB::table('focus_session_logs')->insert([
            'user_id' => $member->id,
            'started_at' => $day->copy()->setTime(10, 0),
            'ended_at' => $day->copy()->setTime(10, 45),
            'duration_minutes' => 45,
            'completed' => true,
            'created_at' => $day,
            'updated_at' => $day,
        ]);
        DB::table('app_block_logs')->insert([
            'user_id' => $member->id,
            'event_type' => 'block',
            'app_name' => 'Instagram',
            'package_name' => 'com.instagram.android',
            'blocked_at' => $day->copy()->setTime(11, 0),
            'attempted' => true,
            'success' => true,
            'time_saved_minutes' => 15,
            'created_at' => $day,
            'updated_at' => $day,
        ]);
        DB::table('emotion_logs')->insert([
            'user_id' => $member->id,
            'emotion' => 'happy',
            'logged_at' => $day->copy()->setTime(12, 0),
            'created_at' => $day,
            'updated_at' => $day,
        ]);

        app(OrganizationMetricsAggregator::class)->aggregateOrganizationForDate($org, $day);

        $this->actingAsDashboard($analyst);
        $this->getJson("/api/v1/organizations/{$org->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.min_group_size', 20)
            ->assertJsonPath('data.summary.monotasking_blocks', null)
            ->assertJsonPath('data.summary.blocked_opens', null)
            ->assertJsonPath('data.summary.reclaimed_hours', null)
            ->assertJsonPath('data.summary.suppression_reasons.focus_per_member', 'Fewer than 20 distinct members contributed to focus_per_member in the selected range.')
            ->assertJsonPath('data.days.0.mood_responses', null)
            ->assertJsonPath('data.days.0.mood_average', null)
            ->assertJsonPath('data.summary.wellbeing_locked', true)
            ->assertJsonPath('data.summary.wellbeing_lock_reason', 'distinct_responder_counts_unavailable')
            ->assertJsonPath('data.summary.mood_average', null);

        // Repeated responses cannot unlock mood data before distinct responder counts are collected.
        OrganizationDailyMetric::query()
            ->where('organization_id', $org->id)
            ->update(['mood_response_count' => 25, 'average_mood_score' => 4.2]);

        $this->getJson("/api/v1/organizations/{$org->id}/reports/summary?range=7d")
            ->assertOk()
            ->assertJsonPath('data.summary.wellbeing_locked', true)
            ->assertJsonPath('data.summary.mood_average', null)
            ->assertJsonPath('data.days.0.mood_responses', null)
            ->assertJsonPath('data.days.0.mood_average', null);
    }
}
