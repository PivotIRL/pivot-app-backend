<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\AuditActorType;
use App\Organization\Enums\OrganizationDomainStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class AdminOrganizationDomainsTest extends TestCase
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

    public function test_admin_can_configure_multiple_domains_and_invitations_and_work_email_validate_against_them(): void
    {
        $this->actingAsManager();
        $org = Organization::factory()->create(['name' => 'Digitrends', 'slug' => 'digitrends']);
        $owner = $this->makeOrgUser($org, OrganizationRole::ORG_OWNER);

        // Add digitrends.pk and digitrends.co in one submission from the Admin Dashboard.
        $this->post("/dashboard/organizations/{$org->id}/domains", [
            'domain' => '@Digitrends.PK, digitrends.co',
            'verify_immediately' => '1',
            'include_subdomains' => '0',
        ])
            ->assertRedirect(route('admin.organizations.show', $org).'#domains')
            ->assertSessionHasNoErrors();

        $pk = OrganizationDomain::where('organization_id', $org->id)->where('domain', 'digitrends.pk')->firstOrFail();
        $co = OrganizationDomain::where('organization_id', $org->id)->where('domain', 'digitrends.co')->firstOrFail();

        $this->assertSame(OrganizationDomainStatus::VERIFIED, $pk->status);
        $this->assertSame('manual', $pk->verification_method);
        $this->assertTrue($pk->is_primary);

        $this->assertSame(OrganizationDomainStatus::VERIFIED, $co->status);
        $this->assertSame('manual', $co->verification_method);
        $this->assertFalse($co->is_primary);

        $this->assertDatabaseHas('organization_audit_logs', [
            'organization_id' => $org->id,
            'action' => AuditAction::ORGANIZATION_DOMAIN_VERIFIED->value,
            'actor_type' => AuditActorType::ADMIN->value,
        ]);

        // Show page displays both configured domains and management controls.
        $this->get("/dashboard/organizations/{$org->id}")
            ->assertOk()
            ->assertSee('digitrends.pk')
            ->assertSee('digitrends.co')
            ->assertSee('Set Primary');

        // Switch to Corporate Portal API as the organization owner.
        $this->app['auth']->forgetGuards();
        $this->actingAsDashboard($owner);

        // Allowed domains pass invitation validation.
        $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
            'email' => 'ali@digitrends.pk',
        ])->assertCreated();

        $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
            'email' => 'SARA@DIGITRENDS.CO',
        ])->assertCreated();

        // Non-matching, lookalike, subdomain (when disabled), and personal emails are rejected.
        foreach ([
            'outsider@gmail.com',
            'other@company.com',
            'spoof@notdigitrends.pk',
            'spoof@digitrends.pk.evil.com',
            'dev@team.digitrends.pk',
        ] as $rejectedEmail) {
            $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
                'email' => $rejectedEmail,
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('email');
        }

        // Work-email self-join also recognizes both configured domains.
        $this->app['auth']->forgetGuards();
        $pkUser = User::create([
            'name' => 'Emp One',
            'email' => 'emp1@digitrends.pk',
            'password' => 'SecretPass123!',
            'status' => 'ready',
        ]);
        Sanctum::actingAs($pkUser);
        $this->postJson('/api/v1/organization/join/work-email')
            ->assertCreated()
            ->assertJsonPath('organization.id', $org->id);

        $this->app['auth']->forgetGuards();
        $coUser = User::create([
            'name' => 'Emp Two',
            'email' => 'emp2@digitrends.co',
            'password' => 'SecretPass123!',
            'status' => 'ready',
        ]);
        Sanctum::actingAs($coUser);
        $this->postJson('/api/v1/organization/join/work-email')
            ->assertCreated()
            ->assertJsonPath('organization.id', $org->id);
    }

    public function test_subdomain_invitations_are_allowed_when_include_subdomains_is_enabled(): void
    {
        $this->actingAsManager();
        $org = Organization::factory()->create();
        $owner = $this->makeOrgUser($org, OrganizationRole::ORG_OWNER);

        $this->post("/dashboard/organizations/{$org->id}/domains", [
            'domain' => 'digitrends.pk',
            'verify_immediately' => '1',
            'include_subdomains' => '1',
        ])->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();
        $this->actingAsDashboard($owner);

        $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
            'email' => 'dev@team.digitrends.pk',
        ])->assertCreated();

        // Lookalike domain without a dot boundary must still fail.
        $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
            'email' => 'dev@fakedigitrends.pk',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_admin_can_add_pending_domain_verify_set_primary_and_remove_it(): void
    {
        $this->actingAsManager();
        $org = Organization::factory()->create();
        $otherOrg = Organization::factory()->create();

        // Add pending domain (verify_immediately unchecked).
        $this->post("/dashboard/organizations/{$org->id}/domains", [
            'domain' => 'digitrends.pk',
        ])->assertSessionHasNoErrors();

        $domain = OrganizationDomain::where('organization_id', $org->id)->where('domain', 'digitrends.pk')->firstOrFail();
        $this->assertSame(OrganizationDomainStatus::PENDING, $domain->status);
        $this->assertNotNull($domain->verification_token);

        // Verify manually.
        $this->post("/dashboard/organizations/{$org->id}/domains/{$domain->id}/verify")
            ->assertRedirect(route('admin.organizations.show', $org).'#domains')
            ->assertSessionHasNoErrors();

        $domain->refresh();
        $this->assertSame(OrganizationDomainStatus::VERIFIED, $domain->status);
        $this->assertTrue($domain->is_primary);

        // Add a second verified domain and switch primary to it.
        $this->post("/dashboard/organizations/{$org->id}/domains", [
            'domain' => 'digitrends.co',
            'verify_immediately' => '1',
        ])->assertSessionHasNoErrors();

        $second = OrganizationDomain::where('organization_id', $org->id)->where('domain', 'digitrends.co')->firstOrFail();
        $this->assertFalse($second->is_primary);

        $this->post("/dashboard/organizations/{$org->id}/domains/{$second->id}/primary")
            ->assertSessionHasNoErrors();

        $this->assertFalse($domain->refresh()->is_primary);
        $this->assertTrue($second->refresh()->is_primary);

        // Cross-org domain route is rejected with 404 (scopeBindings).
        $this->delete("/dashboard/organizations/{$otherOrg->id}/domains/{$second->id}")->assertNotFound();

        // Remove domain from its own organization.
        $this->delete("/dashboard/organizations/{$org->id}/domains/{$domain->id}")
            ->assertRedirect(route('admin.organizations.show', $org).'#domains')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
    }

    public function test_personal_email_domains_invalid_domains_and_other_org_verified_domains_are_rejected(): void
    {
        $this->actingAsManager();
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $ownerB = $this->makeOrgUser($orgB, OrganizationRole::ORG_OWNER);

        // Verify digitrends.pk on Org A.
        $this->post("/dashboard/organizations/{$orgA->id}/domains", [
            'domain' => 'digitrends.pk',
            'verify_immediately' => '1',
        ])->assertSessionHasNoErrors();

        // Admin Dashboard rejects personal providers, invalid format, and already-verified domains.
        foreach (['gmail.com', 'yahoo.co.uk', 'outlook.com', 'not a domain', 'digitrends.pk'] as $badDomain) {
            $this->post("/dashboard/organizations/{$orgB->id}/domains", [
                'domain' => $badDomain,
                'verify_immediately' => '1',
            ])->assertSessionHasErrors('domain');
        }

        // Organization API also rejects personal email domains.
        $this->app['auth']->forgetGuards();
        $this->actingAsDashboard($ownerB);

        $this->postJson("/api/v1/organizations/{$orgB->id}/domains", [
            'domain' => 'gmail.com',
        ])->assertStatus(422)->assertJsonValidationErrors('domain');

        $this->postJson("/api/v1/organizations/{$orgB->id}/domains", [
            'domain' => 'hotmail.co.uk',
        ])->assertStatus(422)->assertJsonValidationErrors('domain');
    }

    public function test_admin_can_configure_initial_domains_while_creating_organization(): void
    {
        $this->actingAsManager();

        $this->post('/dashboard/organizations', [
            'name' => 'Digitrends Group',
            'slug' => 'digitrends-group',
            'organization_type' => 'CORPORATE',
            'package_code' => 'STANDARD',
            'seat_limit' => 50,
            'contract_start_at' => now()->subDay()->format('Y-m-d\TH:i'),
            'contract_end_at' => now()->addYear()->format('Y-m-d\TH:i'),
            'timezone' => 'UTC',
            'initial_domains' => 'digitrends.pk, digitrends.co',
            'initial_domains_verify' => '1',
            'initial_domains_include_subdomains' => '0',
            'portal_users' => [
                [
                    'name' => 'Org Owner',
                    'email' => 'owner@digitrends.pk',
                    'role' => 'ORG_OWNER',
                    'password' => 'StrongPass123!@#',
                ],
            ],
        ])->assertSessionHasNoErrors();

        $org = Organization::where('slug', 'digitrends-group')->firstOrFail();

        $this->assertSame(
            ['digitrends.co', 'digitrends.pk'],
            $org->domains()->orderBy('domain')->pluck('domain')->all(),
        );
        $this->assertSame(
            2,
            $org->domains()->where('status', OrganizationDomainStatus::VERIFIED)->count(),
        );
        $this->assertSame(
            'digitrends.pk',
            $org->domains()->where('is_primary', true)->value('domain'),
        );
    }

    public function test_pending_domains_do_not_restrict_invitations_until_verified(): void
    {
        $this->actingAsManager();
        $org = Organization::factory()->create();
        $owner = $this->makeOrgUser($org, OrganizationRole::ORG_OWNER);

        $this->post("/dashboard/organizations/{$org->id}/domains", [
            'domain' => 'digitrends.pk',
        ])->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();
        $this->actingAsDashboard($owner);

        // No verified domains yet, so invitations are not blocked by pending claims.
        $this->postJson("/api/v1/organizations/{$org->id}/invitations", [
            'email' => 'contractor@other.test',
        ])->assertCreated();
    }
}
