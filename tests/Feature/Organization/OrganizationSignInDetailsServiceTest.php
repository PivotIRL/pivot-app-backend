<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Mail\OrganizationDashboardPasswordMail;
use App\Organization\Mail\OrganizationSignInDetailsMail;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use App\Organization\Repositories\OrganizationDashboardAccountRepository;
use App\Organization\Services\OrganizationDashboardProvisioningService;
use App\Organization\Services\OrganizationSignInDetailsService;
use App\Organization\Services\PivotRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

/**
 * First-time dashboard sign-in details: sent when a dashboard role is given to someone without a
 * dashboard password, only after the transaction commits, and undone when the email cannot be sent.
 */
class OrganizationSignInDetailsServiceTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // The test mailer is "array", which the guard refuses unless this is on (never in production or staging).
        config(['organization.dashboard.reset_code_allow_log_mailer' => true]);
    }

    // --- Successful delivery ---

    public function test_assigning_a_dashboard_role_emails_a_password_that_signs_in(): void
    {
        $organization = Organization::factory()->create(['name' => 'Acme Health']);
        $target = $this->makeMember($organization);
        $appPasswordHash = $target->password;
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $this->actingAsDashboard($owner);

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $account = OrganizationDashboardAccount::where('user_id', $target->id)->sole();
        $password = $this->sentPassword($account->email);

        $this->assertSame(14, strlen($password));
        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789]+$/', $password);
        $this->assertNotSame($password, $account->password);
        $this->assertTrue(Hash::check($password, $account->password));
        $this->assertNotNull($account->password_set_at);
        $this->assertSame($appPasswordHash, $target->fresh()->password, 'The Pivot app password must not change.');
        Mail::assertNotSent(OrganizationDashboardPasswordMail::class);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/organization/auth/login', ['email' => $account->email, 'password' => $password])
            ->assertOk()
            ->assertJsonPath('dashboard_account.status', 'active');
    }

    public function test_the_email_uses_the_dashboard_template_with_the_organization_and_role(): void
    {
        $organization = Organization::factory()->create(['name' => 'Acme Health']);
        $target = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ANALYST)->assertCreated();

        Mail::assertSent(OrganizationSignInDetailsMail::class, fn (OrganizationSignInDetailsMail $mail) => $mail->hasTo(strtolower($target->email))
            && $mail->isDashboard
            && $mail->role === OrganizationRole::ORG_ANALYST
            && $mail->organizationName === 'Acme Health');
        Mail::assertSentCount(1);
    }

    public function test_a_successful_send_is_audited_without_the_password(): void
    {
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $this->actingAsDashboard($owner);

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $account = OrganizationDashboardAccount::where('user_id', $target->id)->sole();
        $password = $this->sentPassword($account->email);
        $entry = $this->auditEntries()->sole();

        $this->assertSame((int) $organization->id, (int) $entry->organization_id);
        $this->assertSame((int) $owner->id, (int) $entry->actor_user_id);
        $this->assertSame($account->id, (int) $entry->target_id);
        $this->assertSame(['role' => 'ORG_ADMIN', 'sign_in_to' => 'dashboard'], $entry->metadata);
        $this->assertStringNotContainsString($password, json_encode($entry->getAttributes()));
    }

    public function test_accepting_an_admin_invitation_sends_sign_in_details_with_the_inviter_as_actor(): void
    {
        $organization = Organization::factory()->create();
        $invitee = $this->makeUser();
        $owner = $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER);
        $this->actingAsDashboard($owner);

        $token = $this->postJson("/api/v1/organizations/{$organization->id}/invitations", [
            'email' => $invitee->email,
            'role' => OrganizationRole::ORG_ADMIN->value,
        ])->assertCreated()->json('one_time_token');

        Mail::assertNotSent(OrganizationSignInDetailsMail::class);

        Sanctum::actingAs($invitee);
        $this->postJson('/api/v1/organization/invitations/accept', ['token' => $token])->assertCreated();

        $account = OrganizationDashboardAccount::where('user_id', $invitee->id)->sole();
        $this->assertTrue(Hash::check($this->sentPassword($account->email), $account->password));
        $this->assertSame((int) $owner->id, (int) $this->auditEntries()->sole()->actor_user_id);
    }

    public function test_an_outstanding_setup_link_is_cleared_once_the_details_are_sent(): void
    {
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $account = $this->makeDashboardAccount($target, withPassword: false);
        DB::table('organization_dashboard_password_resets')->insert([
            'email' => $account->email,
            'token' => Hash::make('old-setup-token'),
            'created_at' => now(),
        ]);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $this->sentPassword($account->email);
        $this->assertDatabaseMissing('organization_dashboard_password_resets', ['email' => $account->email]);
    }

    // --- Only after the transaction commits ---

    public function test_the_email_waits_for_the_transaction_to_commit(): void
    {
        [$user, $organization, $actor] = $this->adminWithoutAccount();
        $provisioning = app(OrganizationDashboardProvisioningService::class);

        DB::transaction(function () use ($provisioning, $user, $organization, $actor) {
            $provisioning->provision($user, $organization, OrganizationRole::ORG_ADMIN, $actor);

            Mail::assertNothingSent();
            $this->assertNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
        });

        Mail::assertSent(OrganizationSignInDetailsMail::class);
        $this->assertNotNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
    }

    public function test_nothing_is_sent_or_stored_when_the_transaction_rolls_back(): void
    {
        [$user, $organization, $actor] = $this->adminWithoutAccount();
        $provisioning = app(OrganizationDashboardProvisioningService::class);

        try {
            DB::transaction(function () use ($provisioning, $user, $organization, $actor) {
                $provisioning->provision($user, $organization, OrganizationRole::ORG_ADMIN, $actor);

                throw new RuntimeException('Rolled back.');
            });
        } catch (RuntimeException) {
        }

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('organization_dashboard_accounts', ['user_id' => $user->id]);
        $this->assertSame(0, $this->auditEntries()->count());
    }

    // --- Failure handling ---

    public function test_a_delivery_failure_leaves_the_account_pending_setup_without_an_audit_record(): void
    {
        $this->useFailingMailer();
        Log::spy();
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $account = OrganizationDashboardAccount::where('user_id', $target->id)->sole();
        $this->assertNull($account->password);
        $this->assertNull($account->password_set_at);
        $this->assertFalse($account->hasPassword());
        $this->assertDatabaseHas('organization_role_assignments', ['user_id' => $target->id, 'role' => 'ORG_ADMIN']);
        $this->assertSame(0, $this->auditEntries()->count());

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'could not be sent')
            && $context['error'] === TransportException::class
            && $context['dashboard_account_id'] === $account->id
            && $context['password_cleared'] === true
            && ! array_key_exists('password', $context)
            && ! str_contains(json_encode($context), 'Connection refused'))->once();
    }

    public function test_after_a_failed_send_the_person_can_still_use_forgot_password(): void
    {
        $this->useFailingMailer();
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));
        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        Mail::fake();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/organization/auth/forgot-password', ['email' => $target->email])->assertOk();

        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->isSetup);
    }

    public function test_a_mail_configuration_failure_leaves_the_account_pending_setup(): void
    {
        config(['organization.dashboard.url' => null]);
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $target->id)->sole()->password);
        Mail::assertNothingSent();
        $this->assertSame(0, $this->auditEntries()->count());
    }

    public function test_a_failure_to_save_the_password_sends_nothing_and_is_not_reported(): void
    {
        Log::spy();
        $this->app->instance(OrganizationDashboardAccountRepositoryInterface::class, new class extends OrganizationDashboardAccountRepository
        {
            public function setPassword(OrganizationDashboardAccount $account, string $password): OrganizationDashboardAccount
            {
                throw new RuntimeException('database unavailable');
            }
        });
        [$user, $organization, $actor] = $this->adminWithoutAccount();

        app(OrganizationDashboardProvisioningService::class)->provision($user, $organization, OrganizationRole::ORG_ADMIN, $actor);

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
        Mail::assertNothingSent();
        $this->assertSame(0, $this->auditEntries()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'could not be saved')
            && $context['error'] === RuntimeException::class
            && ! str_contains(json_encode($context), 'database unavailable'))->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_failed_cleanup_after_a_failed_send_is_logged_and_not_thrown(): void
    {
        $this->useFailingMailer();
        Log::spy();
        $this->app->instance(OrganizationDashboardAccountRepositoryInterface::class, new class extends OrganizationDashboardAccountRepository
        {
            public function clearPasswordIfUnchanged(OrganizationDashboardAccount $account, string $passwordHash): bool
            {
                throw new RuntimeException('database unavailable');
            }
        });
        [$user, $organization, $actor] = $this->adminWithoutAccount();

        app(OrganizationDashboardProvisioningService::class)->provision($user, $organization, OrganizationRole::ORG_ADMIN, $actor);

        $this->assertSame(0, $this->auditEntries()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'could not be sent')
            && $context['password_cleared'] === false)->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_password_set_meanwhile_is_never_cleared_by_a_failed_send(): void
    {
        $user = $this->makeUser();
        $account = $this->makeDashboardAccount($user, withPassword: true);
        $hashBefore = $account->password;

        $cleared = app(OrganizationDashboardAccountRepositoryInterface::class)
            ->clearPasswordIfUnchanged($account, Hash::make('a-different-password'));

        $this->assertFalse($cleared);
        $this->assertSame($hashBefore, $account->fresh()->password);
    }

    // --- Unsafe mailers fall back to the setup link ---

    public function test_the_array_mailer_without_the_opt_in_sends_the_setup_link_instead(): void
    {
        config(['organization.dashboard.reset_code_allow_log_mailer' => false]);
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $target->id)->sole()->password);
        Mail::assertNotSent(OrganizationSignInDetailsMail::class);
        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->isSetup);
        $this->assertSame(0, $this->auditEntries()->count());
    }

    public function test_the_log_mailer_in_production_sends_the_setup_link_even_with_the_opt_in(): void
    {
        config(['mail.default' => 'log']);
        $this->app['env'] = 'production';
        [$user, $organization, $actor] = $this->adminWithoutAccount();

        app(OrganizationDashboardProvisioningService::class)->provision($user, $organization, OrganizationRole::ORG_ADMIN, $actor);

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
        Mail::assertNotSent(OrganizationSignInDetailsMail::class);
        Mail::assertSent(OrganizationDashboardPasswordMail::class);
    }

    // --- Existing behaviour is kept ---

    public function test_an_account_that_already_has_a_password_gets_no_email_and_keeps_it(): void
    {
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $account = $this->makeDashboardAccount($target, withPassword: true);
        $hashBefore = $account->password;
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $this->assertSame($hashBefore, $account->fresh()->password);
        Mail::assertNothingSent();
        $this->assertSame(0, $this->auditEntries()->count());
    }

    public function test_a_disabled_account_gets_no_email(): void
    {
        $organization = Organization::factory()->create();
        $target = $this->makeMember($organization);
        $this->makeDashboardAccount($target, withPassword: false)->forceFill(['disabled_at' => now()])->save();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_OWNER));

        $this->assignRole($organization, $target->id, OrganizationRole::ORG_ADMIN)->assertCreated();

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $target->id)->sole()->password);
        Mail::assertNothingSent();
    }

    public function test_org_member_never_gets_a_generated_password(): void
    {
        $user = $this->makeUser();
        $appPasswordHash = $user->password;
        $account = $this->makeDashboardAccount($user, withPassword: false);

        try {
            app(OrganizationSignInDetailsService::class)
                ->sendDashboardDetails($account, Organization::factory()->create(), OrganizationRole::ORG_MEMBER);
            $this->fail('ORG_MEMBER must be refused.');
        } catch (InvalidArgumentException) {
        }

        $this->assertNull($account->fresh()->password);
        $this->assertSame($appPasswordHash, $user->fresh()->password);
        Mail::assertNothingSent();
    }

    public function test_a_pivot_staff_role_still_gets_the_setup_link(): void
    {
        $user = $this->makeUser();

        app(PivotRoleService::class)->grant($user, PivotRole::PIVOT_SUPPORT);

        $this->assertNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->isSetup);
        Mail::assertNotSent(OrganizationSignInDetailsMail::class);
    }

    public function test_the_provisioning_command_resend_still_uses_setup_links(): void
    {
        $organization = Organization::factory()->create();
        $user = $this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN);
        $this->makeDashboardAccount($user, withPassword: false);

        $counts = app(OrganizationDashboardProvisioningService::class)->provisionExisting(resend: true);

        $this->assertSame(1, $counts['provisioned']);
        $this->assertNull(OrganizationDashboardAccount::where('user_id', $user->id)->sole()->password);
        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->isSetup);
        Mail::assertNotSent(OrganizationSignInDetailsMail::class);
    }

    // --- Helpers ---

    private function assignRole(Organization $organization, int $userId, OrganizationRole $role)
    {
        return $this->postJson("/api/v1/organizations/{$organization->id}/roles", [
            'user_id' => $userId,
            'role' => $role->value,
        ]);
    }

    /**
     * @return array{0: User, 1: Organization, 2: User}
     */
    private function adminWithoutAccount(): array
    {
        $organization = Organization::factory()->create();

        return [$this->makeMember($organization), $organization, $this->makeOrgUser($organization, OrganizationRole::ORG_OWNER)];
    }

    // The password from the one sign-in details email sent to $email.
    private function sentPassword(string $email): string
    {
        $passwords = [];

        Mail::assertSent(OrganizationSignInDetailsMail::class, function (OrganizationSignInDetailsMail $mail) use ($email, &$passwords) {
            if ($mail->hasTo($email)) {
                $passwords[] = $mail->password;
            }

            return true;
        });

        $this->assertCount(1, $passwords, "Expected exactly one sign-in details email to {$email}.");

        return $passwords[0];
    }

    private function auditEntries()
    {
        return OrganizationAuditLog::query()->where('action', AuditAction::SIGN_IN_DETAILS_SENT->value);
    }

    // A real (not faked) mailer whose transport fails like an unreachable SMTP server.
    private function useFailingMailer(): void
    {
        // Undo setUp's Mail::fake(): a fake mailer never fails. The fake is also bound as "mail.manager"
        // in the container, so the real manager is taken from the fake itself, as Mail::fake() does.
        Mail::swap(Mail::getFacadeRoot()->manager);

        Mail::extend('failing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connection refused');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });

        config([
            'mail.default' => 'failing',
            'mail.mailers.failing' => ['transport' => 'failing'],
        ]);
    }
}
