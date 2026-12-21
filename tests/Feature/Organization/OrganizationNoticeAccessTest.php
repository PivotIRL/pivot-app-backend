<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\Package;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * Organization notices on the dashboard: members (notices.view) read published, unexpired notices only;
 * administrators read everything; only notices.manage writes. Global Announcements are not involved.
 */
class OrganizationNoticeAccessTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const NO_ACCESS = 'You do not have access to this organization.';

    private const NO_SETTINGS = "You do not have permission to update this organization's settings.";

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create([
            'status' => OrganizationStatus::ACTIVE,
            'package_code' => Package::PREMIUM,
            'contract_start_at' => now()->subDays(5),
            'contract_end_at' => now()->addMonths(6),
        ]);
    }

    // --- Members read ---

    public function test_a_member_lists_only_published_and_unexpired_notices(): void
    {
        $current = $this->notice(['title' => 'Current', 'published_at' => now()->subDay()]);
        $undated = $this->notice(['title' => 'Undated', 'published_at' => null]);
        $expiring = $this->notice(['title' => 'Expiring later', 'published_at' => now()->subDay(), 'expires_at' => now()->addDay()]);
        $this->notice(['title' => 'Scheduled', 'published_at' => now()->addDay()]);
        $this->notice(['title' => 'Expired', 'published_at' => now()->subWeek(), 'expires_at' => now()->subDay()]);
        $this->notice(['title' => 'Elsewhere'], Organization::factory()->create());
        $this->actingAsMember();

        $ids = $this->getJson($this->url('notices'))->assertOk()->json('data.*.id');

        $this->assertEqualsCanonicalizing(
            [(string) $current->id, (string) $undated->id, (string) $expiring->id],
            $ids,
        );
    }

    public function test_a_member_sees_a_published_notice(): void
    {
        $notice = $this->notice(['title' => 'Wellbeing Week', 'published_at' => now()->subHour()]);
        $this->actingAsMember();

        $this->getJson($this->url("notices/{$notice->id}"))
            ->assertOk()
            ->assertJsonPath('data.id', (string) $notice->id)
            ->assertJsonPath('data.title', 'Wellbeing Week');
    }

    #[DataProvider('noticesHiddenFromMembers')]
    public function test_a_hidden_notice_answers_like_a_missing_one(string $published, ?string $expires): void
    {
        $notice = $this->notice([
            'published_at' => now()->modify($published),
            'expires_at' => $expires ? now()->modify($expires) : null,
        ]);
        $this->actingAsMember();

        $this->getJson($this->url("notices/{$notice->id}"))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
        $this->getJson($this->url('notices/999999'))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public static function noticesHiddenFromMembers(): array
    {
        return [
            'scheduled' => ['+1 day', null],
            'expired' => ['-1 week', '-1 day'],
        ];
    }

    public function test_a_notice_of_another_organization_is_not_found(): void
    {
        $other = $this->notice([], Organization::factory()->create());

        $this->actingAsMember();
        $this->getJson($this->url("notices/{$other->id}"))->assertNotFound();

        $this->actingAsDashboard($this->makeOrgUser($this->organization, OrganizationRole::ORG_OWNER));
        $this->getJson($this->url("notices/{$other->id}"))->assertNotFound();
        $this->patchJson($this->url("notices/{$other->id}"), ['title' => 'Changed'])->assertNotFound();
        $this->deleteJson($this->url("notices/{$other->id}"))->assertNotFound();

        $this->assertSame('Notice', $other->fresh()->title);
    }

    // --- Members cannot write ---

    #[DataProvider('writeRequests')]
    public function test_a_member_cannot_change_notices(string $method, string $path): void
    {
        $notice = $this->notice(['title' => 'Original']);
        $member = $this->actingAsMember();

        $this->json($method, $this->url(str_replace('{notice}', (string) $notice->id, $path)), [
            'title' => 'Changed',
            'body' => 'Changed body',
        ])->assertForbidden()->assertExactJson(['message' => self::NO_ACCESS]);

        $this->assertSame(1, OrganizationNotice::count());
        $this->assertSame('Original', $notice->fresh()->title);
        $this->assertDatabaseHas('organization_audit_logs', [
            'action' => AuditAction::TENANT_ACCESS_DENIED->value,
            'actor_user_id' => $member->id,
        ]);
    }

    public static function writeRequests(): array
    {
        return [
            'create' => ['POST', 'notices'],
            'update (PUT)' => ['PUT', 'notices/{notice}'],
            'update (PATCH)' => ['PATCH', 'notices/{notice}'],
            'delete' => ['DELETE', 'notices/{notice}'],
        ];
    }

    // --- Who gets member access ---

    public function test_a_member_of_another_organization_is_told_it_does_not_exist(): void
    {
        $this->actingAsDashboard($this->makeMember(Organization::factory()->create()));

        $this->getJson($this->url('notices'))
            ->assertNotFound()
            ->assertExactJson(['message' => 'Organization not found.']);
    }

    public function test_a_suspended_member_is_refused(): void
    {
        $member = $this->makeMember($this->organization);
        $member->organizationMemberships()->update(['status' => MembershipStatus::SUSPENDED]);
        $this->actingAsDashboard($member);

        $this->getJson($this->url('notices'))
            ->assertForbidden()
            ->assertExactJson(['message' => 'You do not have access to the Organization Dashboard.']);
    }

    public function test_a_member_of_a_suspended_organization_is_refused(): void
    {
        $organization = Organization::factory()->suspended()->create();
        $this->actingAsDashboard($this->makeMember($organization));

        $this->getJson("/api/v1/organizations/{$organization->id}/notices")
            ->assertForbidden()
            ->assertExactJson(['message' => 'You do not have access to the Organization Dashboard.']);
    }

    public function test_a_member_is_told_about_notices_view(): void
    {
        $this->actingAsMember();

        $this->getJson('/api/v1/organization/me')
            ->assertOk()
            ->assertJsonPath('organizations.0.permissions', ['events.view', 'workshops.view', 'notices.view', 'teams.view', 'focus_sessions.view', 'reports.view']);
    }

    // --- Everyone else is unchanged ---

    #[DataProvider('administrators')]
    public function test_administrators_read_every_notice(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $scheduled = $this->notice(['published_at' => now()->addDay()]);
        $expired = $this->notice(['published_at' => now()->subWeek(), 'expires_at' => now()->subDay()]);
        $this->actingAsDashboard($this->administrator($orgRole, $pivotRole));

        $this->assertEqualsCanonicalizing(
            [(string) $scheduled->id, (string) $expired->id],
            $this->getJson($this->url('notices'))->assertOk()->json('data.*.id'),
        );
        $this->getJson($this->url("notices/{$scheduled->id}"))->assertOk();
        $this->getJson($this->url("notices/{$expired->id}"))->assertOk();
    }

    #[DataProvider('administrators')]
    public function test_only_owners_admins_and_super_admins_write_notices(?OrganizationRole $orgRole, ?PivotRole $pivotRole, bool $canWrite): void
    {
        $notice = $this->notice(['title' => 'Original']);
        $this->actingAsDashboard($this->administrator($orgRole, $pivotRole));

        $create = $this->postJson($this->url('notices'), ['title' => 'New', 'body' => 'Body']);
        $update = $this->patchJson($this->url("notices/{$notice->id}"), ['title' => 'Changed']);
        $delete = $this->deleteJson($this->url("notices/{$notice->id}"));

        if ($canWrite) {
            $create->assertCreated();
            $update->assertOk()->assertJsonPath('data.title', 'Changed');
            $delete->assertOk()->assertExactJson(['message' => 'Notice deleted.']);
            $this->assertDatabaseMissing('organization_notices', ['id' => $notice->id]);

            return;
        }

        foreach ([$create, $update, $delete] as $response) {
            $response->assertForbidden()->assertExactJson(['message' => self::NO_SETTINGS]);
        }
        $this->assertSame(1, OrganizationNotice::count());
        $this->assertSame('Original', $notice->fresh()->title);
    }

    public static function administrators(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, null, true],
            'admin' => [OrganizationRole::ORG_ADMIN, null, true],
            'analyst' => [OrganizationRole::ORG_ANALYST, null, false],
            'super admin' => [null, PivotRole::PIVOT_SUPER_ADMIN, true],
            'support' => [null, PivotRole::PIVOT_SUPPORT, false],
        ];
    }

    public function test_an_analyst_with_a_member_assignment_keeps_analyst_permissions_and_reads_every_notice(): void
    {
        $scheduled = $this->notice(['published_at' => now()->addDay()]);
        $analyst = $this->makeOrgUser($this->organization, OrganizationRole::ORG_ANALYST);
        $this->grantRole($analyst, $this->organization, OrganizationRole::ORG_MEMBER);
        $this->actingAsDashboard($analyst);

        $this->getJson('/api/v1/organization/me')
            ->assertOk()
            ->assertJsonPath('organizations.0.permissions', ['organization.view', 'workshops.view', 'reports.view']);
        $this->getJson($this->url("notices/{$scheduled->id}"))->assertOk();
        $this->postJson($this->url('notices'), ['title' => 'New', 'body' => 'Body'])
            ->assertForbidden()
            ->assertExactJson(['message' => self::NO_SETTINGS]);
    }

    // --- The mobile Hub is unchanged ---

    public function test_the_mobile_hub_and_the_member_dashboard_show_the_same_notices(): void
    {
        $pinned = $this->notice(['title' => 'Pinned', 'is_pinned' => true, 'published_at' => now()->subDays(2)]);
        $recent = $this->notice(['title' => 'Recent', 'published_at' => now()->subHour()]);
        $undated = $this->notice(['title' => 'Undated', 'published_at' => null]);
        $this->notice(['title' => 'Scheduled', 'published_at' => now()->addDay()]);
        $this->notice(['title' => 'Expired', 'published_at' => now()->subWeek(), 'expires_at' => now()->subMinute()]);
        $member = $this->makeMember($this->organization);

        Sanctum::actingAs($member);
        $hub = $this->getJson('/api/v1/organization/hub')->assertOk()->json('data.notices.*.id');

        $this->assertSame((string) $pinned->id, $hub[0]);
        $this->assertEqualsCanonicalizing(
            [(string) $pinned->id, (string) $recent->id, (string) $undated->id],
            $hub,
        );

        $this->actingAsDashboard($member);
        $this->assertEqualsCanonicalizing($hub, $this->getJson($this->url('notices'))->assertOk()->json('data.*.id'));
    }

    // --- Helpers ---

    private function actingAsMember(): User
    {
        $member = $this->makeMember($this->organization);
        $this->actingAsDashboard($member);

        return $member;
    }

    private function administrator(?OrganizationRole $orgRole, ?PivotRole $pivotRole): User
    {
        return $pivotRole
            ? $this->makeStaff($pivotRole)
            : $this->makeOrgUser($this->organization, $orgRole);
    }

    private function url(string $path): string
    {
        return "/api/v1/organizations/{$this->organization->id}/{$path}";
    }

    private function notice(array $attributes, ?Organization $organization = null): OrganizationNotice
    {
        return ($organization ?? $this->organization)->notices()->create($attributes + [
            'title' => 'Notice',
            'body' => 'Notice body',
            'is_pinned' => false,
            'published_at' => now()->subDay(),
        ]);
    }
}
