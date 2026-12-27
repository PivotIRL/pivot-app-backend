<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\AuditActorType;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class AdminOrganizationPortalUsersTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const MANAGER_EMAIL = 'org-manager@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['organization.admin_dashboard.manager_emails' => [self::MANAGER_EMAIL]]);
    }

    private function actingAsManager(): Admin
    {
        $admin = Admin::firstOrCreate(
            ['email' => self::MANAGER_EMAIL],
            [
                'name' => 'Organization Manager',
                'password' => bcrypt('secret'),
                'status' => 'active',
            ],
        );

        $this->actingAs($admin, 'admin');

        return $admin;
    }

    private function orgPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nova Corp',
            'slug' => 'nova-corp',
            'organization_type' => 'CORPORATE',
            'account_type' => '',
            'package_code' => 'STANDARD',
            'seat_limit' => 30,
            'contract_start_at' => now()->subDay()->format('Y-m-d\TH:i'),
            'contract_end_at' => now()->addYear()->format('Y-m-d\TH:i'),
            'timezone' => 'UTC',
            'country_code' => 'US',
            'portal_users_submitted' => '1',
            'portal_users' => [
                [
                    'name' => 'Alice Owner',
                    'email' => 'alice@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'OwnerPass123!@#',
                ],
            ],
        ], $overrides);
    }

    public function test_admin_can_create_organization_with_multiple_portal_users_and_each_can_login_strictly_to_their_org(): void
    {
        $this->actingAsManager();
        $otherOrg = Organization::factory()->create(['name' => 'Other Corp', 'slug' => 'other-corp']);

        $this->post('/dashboard/organizations', $this->orgPayload([
            'portal_users' => [
                [
                    'name' => 'Alice Owner',
                    'email' => 'ALICE@nova.test ',
                    'role' => 'ORG_OWNER',
                    'password' => 'OwnerPass123!@#',
                ],
                [
                    'name' => 'Bob Admin',
                    'email' => 'bob@nova.test',
                    'role' => 'ORG_ADMIN',
                    'password' => 'AdminPass123!@#',
                ],
                [
                    'name' => 'Cara Analyst',
                    'email' => 'cara@nova.test',
                    'role' => 'ORG_ANALYST',
                    'password' => 'AnalystPass123!@#',
                ],
            ],
        ]))->assertSessionHasNoErrors();

        $org = Organization::where('slug', 'nova-corp')->firstOrFail();

        // Admin-chosen passwords are never overwritten by automatic provisioning mail.
        Mail::assertNothingSent();

        // Show page lists all three portal contacts.
        $this->get("/dashboard/organizations/{$org->id}")
            ->assertOk()
            ->assertSee('Corporate Portal Logins')
            ->assertSee('Alice Owner')
            ->assertSee('alice@nova.test')
            ->assertSee('Bob Admin')
            ->assertSee('bob@nova.test')
            ->assertSee('Cara Analyst')
            ->assertSee('cara@nova.test');

        // Passwords are isolated from users.password and never written to audit metadata.
        $alice = User::where('email', 'alice@nova.test')->firstOrFail();
        $this->assertFalse(Hash::check('OwnerPass123!@#', $alice->password));

        $logs = OrganizationAuditLog::where('organization_id', $org->id)->get();
        foreach ($logs as $log) {
            $encoded = json_encode($log->metadata ?? []);
            $this->assertStringNotContainsString('OwnerPass123!@#', $encoded);
            $this->assertStringNotContainsString('AdminPass123!@#', $encoded);
            $this->assertStringNotContainsString('AnalystPass123!@#', $encoded);
            $this->assertSame(AuditActorType::ADMIN, $log->actor_type);
        }

        // Switch to pure API requests (no admin session guard).
        $this->app['auth']->forgetGuards();

        // 1. Owner logs in and sees ONLY Nova Corp, and cannot access Other Corp.
        $ownerLogin = $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'alice@nova.test',
            'password' => 'OwnerPass123!@#',
        ])->assertOk();

        $ownerToken = $ownerLogin->json('access_token');
        $ownerOrgs = $ownerLogin->json('organizations');
        $this->assertCount(1, $ownerOrgs);
        $this->assertSame((int) $org->id, $ownerOrgs[0]['organization']['id']);
        $this->assertSame(['ORG_OWNER'], $ownerOrgs[0]['roles']);

        $this->withToken($ownerToken)->getJson("/api/v1/organizations/{$org->id}")->assertOk();
        $this->withToken($ownerToken)->getJson("/api/v1/organizations/{$otherOrg->id}")->assertNotFound();

        // Reset cached guard user before authenticating as a different bearer token.
        $this->app['auth']->forgetGuards();

        // 2. Analyst logs in with read-only access and is denied member/invitation writes.
        $analystLogin = $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'cara@nova.test',
            'password' => 'AnalystPass123!@#',
        ])->assertOk();

        $analystToken = $analystLogin->json('access_token');
        $this->assertSame(['ORG_ANALYST'], $analystLogin->json('organizations.0.roles'));

        $this->withToken($analystToken)->getJson("/api/v1/organizations/{$org->id}")->assertOk();
        $this->withToken($analystToken)->getJson("/api/v1/organizations/{$otherOrg->id}")->assertNotFound();
        $this->withToken($analystToken)->getJson("/api/v1/organizations/{$org->id}/members")->assertForbidden();
    }

    public function test_create_requires_at_least_one_valid_portal_user_and_rolls_back_on_error(): void
    {
        $this->actingAsManager();

        $this->post('/dashboard/organizations', $this->orgPayload(['portal_users' => []]))
            ->assertSessionHasErrors('portal_users');

        $this->post('/dashboard/organizations', $this->orgPayload([
            'portal_users' => [
                [
                    'name' => 'Weak Pass',
                    'email' => 'weak@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'short',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.password');

        $this->post('/dashboard/organizations', $this->orgPayload([
            'portal_users' => [
                [
                    'name' => 'Member Role Not Allowed',
                    'email' => 'member@nova.test',
                    'role' => 'ORG_MEMBER',
                    'password' => 'StrongPass123!@#',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.role');

        $this->post('/dashboard/organizations', $this->orgPayload([
            'portal_users' => [
                [
                    'name' => 'Dup One',
                    'email' => 'dup@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'StrongPass123!@#',
                ],
                [
                    'name' => 'Dup Two',
                    'email' => 'DUP@nova.test',
                    'role' => 'ORG_ADMIN',
                    'password' => 'StrongPass123!@#',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.email');

        $this->assertDatabaseMissing('organizations', ['slug' => 'nova-corp']);
        $this->assertDatabaseMissing('organization_dashboard_accounts', ['email' => 'dup@nova.test']);
    }

    public function test_cannot_assign_email_belonging_to_another_organization_or_pivot_staff(): void
    {
        $this->actingAsManager();

        // Create Org A with owner@orga.test
        $this->post('/dashboard/organizations', $this->orgPayload([
            'name' => 'Org A',
            'slug' => 'org-a',
            'portal_users' => [
                [
                    'name' => 'Org A Owner',
                    'email' => 'owner@orga.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'OrgAPass123!@#',
                ],
            ],
        ]))->assertSessionHasNoErrors();

        $staff = $this->makeStaff(PivotRole::PIVOT_SUPER_ADMIN);

        // Try creating Org B reusing Org A's portal login
        $this->post('/dashboard/organizations', $this->orgPayload([
            'name' => 'Org B',
            'slug' => 'org-b',
            'portal_users' => [
                [
                    'name' => 'Hijack Attempt',
                    'email' => 'owner@orga.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'NewPass123!@#',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.email');

        // Try creating Org B with Pivot staff email
        $this->post('/dashboard/organizations', $this->orgPayload([
            'name' => 'Org B',
            'slug' => 'org-b',
            'portal_users' => [
                [
                    'name' => 'Staff Attempt',
                    'email' => $staff->email,
                    'role' => 'ORG_OWNER',
                    'password' => 'NewPass123!@#',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.email');

        $this->assertDatabaseMissing('organizations', ['slug' => 'org-b']);

        // Org A's password must remain untouched.
        $orgAAccount = OrganizationDashboardAccount::where('email', 'owner@orga.test')->firstOrFail();
        $this->assertTrue(Hash::check('OrgAPass123!@#', $orgAAccount->password));
    }

    public function test_edit_organization_can_add_update_reset_password_disable_and_revoke_portal_users(): void
    {
        $this->actingAsManager();

        $this->post('/dashboard/organizations', $this->orgPayload())->assertSessionHasNoErrors();
        $org = Organization::where('slug', 'nova-corp')->firstOrFail();
        $alice = User::where('email', 'alice@nova.test')->firstOrFail();

        // Edit page prefills existing portal contact without leaking password hash.
        $this->get("/dashboard/organizations/{$org->id}/edit")
            ->assertOk()
            ->assertSee('value="Alice Owner"', false)
            ->assertSee('value="alice@nova.test"', false)
            ->assertDontSee('OwnerPass123!@#');

        // Issue a live dashboard token for Alice before editing.
        $aliceAccount = OrganizationDashboardAccount::where('user_id', $alice->id)->firstOrFail();
        $initialToken = $aliceAccount->createToken(
            OrganizationDashboardAccount::TOKEN_NAME,
            [OrganizationDashboardAccount::TOKEN_ABILITY],
            now()->addHour(),
        )->plainTextToken;

        // 1. Saving unchanged org + unchanged portal user does nothing and preserves token.
        $auditCount = OrganizationAuditLog::count();
        $this->put("/dashboard/organizations/{$org->id}", $this->orgPayload([
            'contract_start_at' => $org->contract_start_at->format('Y-m-d\TH:i'),
            'contract_end_at' => $org->contract_end_at->format('Y-m-d\TH:i'),
            'portal_users' => [
                [
                    'user_id' => $alice->id,
                    'name' => 'Alice Owner',
                    'email' => 'alice@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => '',
                    'is_disabled' => '0',
                ],
            ],
        ]))->assertSessionHas('success', 'No changes were made.');

        $this->assertSame($auditCount, OrganizationAuditLog::count());
        $this->assertSame(1, $aliceAccount->tokens()->count());

        // 2. Edit: change Alice's role & password, and add Bob as Admin.
        $this->put("/dashboard/organizations/{$org->id}", $this->orgPayload([
            'contract_start_at' => $org->contract_start_at->format('Y-m-d\TH:i'),
            'contract_end_at' => $org->contract_end_at->format('Y-m-d\TH:i'),
            'portal_users' => [
                [
                    'user_id' => $alice->id,
                    'name' => 'Alice Renamed',
                    'email' => 'alice.new@nova.test',
                    'role' => 'ORG_ADMIN',
                    'password' => 'UpdatedPass123!@#',
                    'is_disabled' => '0',
                ],
                [
                    'name' => 'Bob Owner',
                    'email' => 'bob@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'BobPass123!@#',
                ],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.organizations.show', $org));

        // Alice's previous token was revoked on password/email change.
        $this->assertSame(0, $aliceAccount->refresh()->tokens()->count());
        $this->assertSame('Alice Renamed', $alice->refresh()->name);
        $this->assertSame('alice.new@nova.test', $alice->email);
        $this->assertSame('alice.new@nova.test', $aliceAccount->email);
        $this->assertTrue(Hash::check('UpdatedPass123!@#', $aliceAccount->password));

        $aliceActiveRoles = OrganizationRoleAssignment::where('organization_id', $org->id)
            ->where('user_id', $alice->id)
            ->whereNull('revoked_at')
            ->pluck('role')
            ->map->value
            ->all();
        $this->assertSame([OrganizationRole::ORG_ADMIN->value], $aliceActiveRoles);

        // Old token is now rejected, new password works, Bob works.
        $this->app['auth']->forgetGuards();
        $this->withToken($initialToken)->getJson("/api/v1/organizations/{$org->id}")->assertUnauthorized();

        $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'alice.new@nova.test',
            'password' => 'OwnerPass123!@#',
        ])->assertUnauthorized();

        $aliceNewToken = $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'alice.new@nova.test',
            'password' => 'UpdatedPass123!@#',
        ])->assertOk()->json('access_token');

        $bobToken = $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'bob@nova.test',
            'password' => 'BobPass123!@#',
        ])->assertOk()->json('access_token');

        $bob = User::where('email', 'bob@nova.test')->firstOrFail();

        // 3. Edit: disable Bob and remove (revoke) Alice.
        $this->actingAsManager();
        $this->put("/dashboard/organizations/{$org->id}", $this->orgPayload([
            'contract_start_at' => $org->contract_start_at->format('Y-m-d\TH:i'),
            'contract_end_at' => $org->contract_end_at->format('Y-m-d\TH:i'),
            'portal_users' => [
                [
                    'user_id' => $bob->id,
                    'name' => 'Bob Owner',
                    'email' => 'bob@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => '',
                    'is_disabled' => '1',
                ],
            ],
        ]))->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();

        // Both Alice (revoked) and Bob (disabled) lose immediate access and cannot sign in.
        $this->withToken($aliceNewToken)->getJson("/api/v1/organizations/{$org->id}")->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($bobToken)->getJson("/api/v1/organizations/{$org->id}")->assertUnauthorized();

        $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'alice.new@nova.test',
            'password' => 'UpdatedPass123!@#',
        ])->assertForbidden();

        $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'bob@nova.test',
            'password' => 'BobPass123!@#',
        ])->assertForbidden();

        // Audit trail captured role revocation and password reset.
        $this->assertTrue(
            OrganizationAuditLog::where('organization_id', $org->id)
                ->where('action', AuditAction::ORGANIZATION_ROLE_REVOKED->value)
                ->exists()
        );
        $this->assertTrue(
            OrganizationAuditLog::where('organization_id', $org->id)
                ->where('action', AuditAction::DASHBOARD_PASSWORD_RESET->value)
                ->exists()
        );
    }

    public function test_edit_rejects_foreign_user_id_injection(): void
    {
        $this->actingAsManager();

        $this->post('/dashboard/organizations', $this->orgPayload([
            'name' => 'Org A',
            'slug' => 'org-a',
            'portal_users' => [
                [
                    'name' => 'Org A Owner',
                    'email' => 'owner@orga.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'OrgAPass123!@#',
                ],
            ],
        ]))->assertSessionHasNoErrors();

        $orgAUser = User::where('email', 'owner@orga.test')->firstOrFail();
        $orgB = Organization::factory()->create(['name' => 'Org B', 'slug' => 'org-b']);

        $this->put("/dashboard/organizations/{$orgB->id}", $this->orgPayload([
            'name' => $orgB->name,
            'slug' => $orgB->slug,
            'contract_start_at' => $orgB->contract_start_at->format('Y-m-d\TH:i'),
            'contract_end_at' => $orgB->contract_end_at->format('Y-m-d\TH:i'),
            'portal_users' => [
                [
                    'user_id' => $orgAUser->id,
                    'name' => 'Tampered',
                    'email' => 'owner@orga.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'HackedPass123!@#',
                ],
            ],
        ]))->assertSessionHasErrors('portal_users.0.user_id');

        $this->assertSame('Org A Owner', $orgAUser->refresh()->name);
    }

    public function test_linking_existing_unattached_mobile_user_keeps_mobile_password_isolated(): void
    {
        $this->actingAsManager();

        $mobileUser = User::create([
            'name' => 'Mobile User',
            'email' => 'mobile@nova.test',
            'password' => 'MobileSecret999!',
            'status' => 'ready',
        ]);

        $this->post('/dashboard/organizations', $this->orgPayload([
            'portal_users' => [
                [
                    'name' => 'Mobile User',
                    'email' => 'mobile@nova.test',
                    'role' => 'ORG_OWNER',
                    'password' => 'PortalSecret123!@#',
                ],
            ],
        ]))->assertSessionHasNoErrors();

        $mobileUser->refresh();
        $this->assertTrue(Hash::check('MobileSecret999!', $mobileUser->password));
        $this->assertFalse(Hash::check('PortalSecret123!@#', $mobileUser->password));

        $account = OrganizationDashboardAccount::where('user_id', $mobileUser->id)->firstOrFail();
        $this->assertTrue(Hash::check('PortalSecret123!@#', $account->password));

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'mobile@nova.test',
            'password' => 'MobileSecret999!',
        ])->assertUnauthorized();

        $this->postJson('/api/v1/organization/auth/login', [
            'email' => 'mobile@nova.test',
            'password' => 'PortalSecret123!@#',
        ])->assertOk();
    }
}
