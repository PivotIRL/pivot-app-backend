<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Mail\OrganizationDashboardPasswordMail;
use App\Organization\Mail\OrganizationDashboardResetCodeMail;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationAuditLog;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationDashboardResetCode;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use App\Organization\Services\AuditLogger;
use App\Organization\Services\OrganizationDashboardResetCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;
use Throwable;

/**
 * Password reset with an emailed 6-digit code: POST organization/auth/forgot-password and /reset-password
 * (password-reset/request and /confirm are aliases).
 * Members also set their first password this way.
 * Parallel-request behaviour is in OrganizationDashboardResetCodeConcurrencyTest.
 */
class OrganizationDashboardResetCodeTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private const REQUEST = '/api/v1/organization/auth/forgot-password';

    private const CONFIRM = '/api/v1/organization/auth/reset-password';

    private const NEW_PASSWORD = 'Another-Pass-456!';

    private const REQUEST_OK = 'If a dashboard account exists for this email, instructions have been sent.';

    private const CONFIRM_OK = 'Your password has been set. Please sign in.';

    private const CONFIRM_FAILED = 'This reset code is invalid or has expired. Request a new code.';

    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->captureLogs();

        // The test mailer is "array", which is refused by default. The guard tests below switch this off again.
        config(['organization.dashboard.reset_code_allow_log_mailer' => true]);
    }

    // --- Helpers ---

    private function activeAccount(): OrganizationDashboardAccount
    {
        return $this->makeDashboardAccount($this->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_ADMIN));
    }

    private function pendingAccount(): OrganizationDashboardAccount
    {
        return $this->makeDashboardAccount(
            $this->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_OWNER),
            withPassword: false,
        );
    }

    private function requestCode(string $email): TestResponse
    {
        return $this->postJson(self::REQUEST, ['email' => $email]);
    }

    private function confirm(string $email, string $code, string $password = self::NEW_PASSWORD, ?string $confirmation = null): TestResponse
    {
        return $this->postJson(self::CONFIRM, [
            'email' => $email,
            'code' => $code,
            'password' => $password,
            'password_confirmation' => $confirmation ?? $password,
        ]);
    }

    /** Requests a code and returns the plain code taken from the (faked) email. */
    private function issueCode(OrganizationDashboardAccount $account): string
    {
        $this->requestCode($account->email)->assertOk();

        return $this->lastCodeMail($account)->code;
    }

    private function lastCodeMail(OrganizationDashboardAccount $account): OrganizationDashboardResetCodeMail
    {
        $sent = Mail::sent(OrganizationDashboardResetCodeMail::class, fn ($mail) => $mail->hasTo($account->email));

        $this->assertNotEmpty($sent, "No reset code email was sent to {$account->email}.");

        return $sent->last();
    }

    private function wrongCodeFor(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }

    private function codeRow(OrganizationDashboardAccount $account): ?OrganizationDashboardResetCode
    {
        return OrganizationDashboardResetCode::query()->where('account_id', $account->id)->first();
    }

    private function assertGenericFailure(TestResponse $response): void
    {
        $response->assertUnprocessable()->assertExactJson(['message' => self::CONFIRM_FAILED]);
    }

    private function captureLogs(): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $text = $event->message;

            foreach ($event->context as $value) {
                $text .= ' '.($value instanceof Throwable
                    ? $value->getMessage().' '.$value->getTraceAsString()
                    : json_encode($value));
            }

            $this->logs[] = $text;
        });
    }

    private function assertNoCodeInLogs(string $code): void
    {
        foreach ($this->logs as $entry) {
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)'.preg_quote($code, '/').'(?!\d)/', $entry);
        }
    }

    // In production each request builds new guards. Tests share one app, so reset them to match.
    private function freshRequest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders();
    }

    private function dashboardToken(OrganizationDashboardAccount $account): string
    {
        return $this->freshRequest()->postJson('/api/v1/organization/auth/login', [
            'email' => $account->email,
            'password' => $this->dashboardPassword,
        ])->assertOk()->json('access_token');
    }

    private function mobileToken(User $user): string
    {
        return $this->freshRequest()->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('token');
    }

    // --- Request ---

    public function test_the_request_response_is_the_same_for_every_account_state(): void
    {
        $active = $this->activeAccount();
        $disabled = $this->activeAccount();
        $disabled->forceFill(['disabled_at' => now()])->save();
        $pending = $this->pendingAccount();

        $responses = collect([$active->email, $disabled->email, $pending->email, 'nobody@example.com'])
            ->map(fn (string $email) => $this->requestCode($email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK])->json());

        $this->assertCount(1, $responses->unique());
    }

    public function test_an_active_account_gets_one_code_email(): void
    {
        $account = $this->activeAccount();

        $this->requestCode($account->email)->assertOk();

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 1);
        Mail::assertNotSent(OrganizationDashboardPasswordMail::class);

        $mail = $this->lastCodeMail($account);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $mail->code);
        $this->assertSame(10, $mail->expiresInMinutes);
        $this->assertSame('127.0.0.1', $mail->ipAddress);
        $this->assertSame($account->user->organizationRoleAssignments()->first()->organization->name, $mail->organizationName);
        $this->assertSame('Your Pivot for Organizations password reset code', $mail->envelope()->subject);
        $this->assertStringNotContainsString($mail->code, $mail->envelope()->subject);
    }

    public function test_only_a_keyed_hash_of_the_code_is_stored(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $row = $this->codeRow($account);

        $this->assertSame(OrganizationDashboardResetCode::hashFor($account->id, $code), $row->code_hash);
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(0, $row->failed_attempts);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, $row->expires_at->timestamp, 5);
        $this->assertEqualsCanonicalizing(
            ['id', 'account_id', 'code_hash', 'failed_attempts', 'expires_at', 'created_at'],
            Schema::getColumnListing('organization_dashboard_reset_codes'),
        );
    }

    public function test_a_second_request_inside_the_cooldown_sends_nothing_and_keeps_the_first_code(): void
    {
        $account = $this->activeAccount();
        $first = $this->issueCode($account);
        $rowId = $this->codeRow($account)->id;

        $this->requestCode($account->email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 1);
        $this->assertSame($rowId, $this->codeRow($account)->id);
        $this->confirm($account->email, $first)->assertOk();
    }

    public function test_a_request_after_the_cooldown_replaces_the_code(): void
    {
        $account = $this->activeAccount();
        $first = $this->issueCode($account);
        $firstRowId = $this->codeRow($account)->id;

        $this->travel(61)->seconds();
        $second = $this->issueCode($account);

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 2);
        $this->assertSame(1, OrganizationDashboardResetCode::query()->where('account_id', $account->id)->count());
        $this->assertNotSame($firstRowId, $this->codeRow($account)->id);

        if ($first !== $second) {
            $this->assertGenericFailure($this->confirm($account->email, $first));
        }

        $this->confirm($account->email, $second)->assertOk();
    }

    public function test_a_pending_setup_account_gets_the_setup_link_and_no_code(): void
    {
        $account = $this->pendingAccount();

        $this->requestCode($account->email)->assertOk();

        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->hasTo($account->email) && $mail->isSetup);
        Mail::assertSent(OrganizationDashboardPasswordMail::class, 1);
        Mail::assertNotSent(OrganizationDashboardResetCodeMail::class);
        $this->assertNull($this->codeRow($account));
        $this->assertGenericFailure($this->confirm($account->email, '123456'));
    }

    // --- Members: first password with a code ---

    public function test_a_member_without_an_account_sets_a_first_password_with_a_code_and_can_sign_in(): void
    {
        $organization = Organization::factory()->create(['name' => 'Acme Health']);
        $member = $this->makeMember($organization);

        $this->requestCode(strtoupper($member->email))->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

        $account = OrganizationDashboardAccount::query()->where('user_id', $member->id)->sole();
        $this->assertSame(strtolower($member->email), $account->email);
        Mail::assertNotSent(OrganizationDashboardPasswordMail::class);
        $mail = $this->lastCodeMail($account);
        $this->assertSame('Acme Health', $mail->organizationName);
        $this->assertFalse($account->fresh()->hasPassword());

        $this->confirm($account->email, $mail->code)->assertOk()->assertExactJson(['message' => self::CONFIRM_OK]);

        $account->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->password));
        $this->assertNotNull($account->password_set_at);
        $this->assertNull($this->codeRow($account));
        $log = OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_PASSWORD_SET->value)->sole();
        $this->assertSame(['method' => 'code'], $log->metadata);
        $this->assertSame($member->id, $log->actor_user_id);

        $token = $this->freshRequest()->postJson('/api/v1/organization/auth/login', [
            'email' => $account->email,
            'password' => self::NEW_PASSWORD,
        ])->assertOk()->assertJsonPath('organizations.0.roles', ['ORG_MEMBER'])->json('access_token');

        $this->freshRequest()->withToken($token)
            ->getJson("/api/v1/organizations/{$organization->id}/events")
            ->assertOk();
        $this->freshRequest()->withToken($token)
            ->postJson("/api/v1/organizations/{$organization->id}/events", [])
            ->assertForbidden();
    }

    public function test_a_member_whose_account_is_pending_setup_gets_a_code_not_a_link(): void
    {
        $member = $this->makeMember(Organization::factory()->create());
        $account = $this->makeDashboardAccount($member, withPassword: false);

        $code = $this->issueCode($account);

        Mail::assertNotSent(OrganizationDashboardPasswordMail::class);
        $this->confirm($account->email, $code)->assertOk();
        $this->assertTrue($account->fresh()->hasPassword());
    }

    public function test_a_member_with_a_password_resets_it_as_before(): void
    {
        $member = $this->makeMember(Organization::factory()->create());
        $account = $this->makeDashboardAccount($member);

        $this->confirm($account->email, $this->issueCode($account))->assertOk();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertDatabaseHas('organization_audit_logs', ['action' => AuditAction::DASHBOARD_PASSWORD_RESET->value]);
        $this->assertDatabaseMissing('organization_audit_logs', ['action' => AuditAction::DASHBOARD_PASSWORD_SET->value]);
    }

    #[DataProvider('usersWhoGetNoAccountFromARequest')]
    public function test_a_request_creates_an_account_only_for_a_member_with_current_access(callable $makeUser): void
    {
        $user = $makeUser($this);

        $this->requestCode($user->email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

        $this->assertDatabaseMissing('organization_dashboard_accounts', ['user_id' => $user->id]);
        Mail::assertNothingSent();
        $this->assertSame(0, OrganizationDashboardResetCode::query()->count());
    }

    public static function usersWhoGetNoAccountFromARequest(): array
    {
        return [
            'no organization' => [fn (self $test) => $test->makeUser()],
            'suspended member' => [function (self $test) {
                $user = $test->makeMember(Organization::factory()->create());
                $user->organizationMemberships()->update(['status' => 'suspended']);

                return $user;
            }],
            'member of a suspended organization' => [fn (self $test) => $test->makeMember(Organization::factory()->suspended()->create())],
            // Dashboard roles are provisioned when the role is given, never from a reset request (unchanged).
            'admin without an account' => [fn (self $test) => $test->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_ADMIN)],
            'pivot staff without an account' => [fn (self $test) => $test->makeStaff(PivotRole::PIVOT_SUPPORT)],
        ];
    }

    public function test_a_member_who_is_also_an_analyst_keeps_the_setup_link(): void
    {
        $organization = Organization::factory()->create();
        $analyst = $this->makeOrgUser($organization, OrganizationRole::ORG_ANALYST);
        $account = $this->makeDashboardAccount($analyst, withPassword: false);

        $this->requestCode($account->email)->assertOk();

        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->hasTo($account->email) && $mail->isSetup);
        Mail::assertNotSent(OrganizationDashboardResetCodeMail::class);
        $this->assertGenericFailure($this->confirm($account->email, '123456'));
    }

    public function test_a_member_code_is_not_sent_to_an_account_created_under_an_older_email(): void
    {
        $member = $this->makeMember(Organization::factory()->create());
        $account = $this->makeDashboardAccount($member, withPassword: false);
        $account->forceFill(['email' => 'old.address@example.com'])->save();

        $this->requestCode($member->email)->assertOk();

        Mail::assertNothingSent();
        $this->assertSame('old.address@example.com', $account->fresh()->email);
    }

    public function test_unknown_and_disabled_accounts_get_no_email_and_no_code(): void
    {
        $disabled = $this->activeAccount();
        $disabled->forceFill(['disabled_at' => now()])->save();

        $this->requestCode($disabled->email)->assertOk();
        $this->requestCode('nobody@example.com')->assertOk();

        Mail::assertNothingSent();
        $this->assertSame(0, OrganizationDashboardResetCode::query()->count());
    }

    public function test_the_request_endpoint_only_checks_the_email_format(): void
    {
        $this->postJson(self::REQUEST, [])->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson(self::REQUEST, ['email' => 'not-an-email'])->assertUnprocessable()->assertJsonValidationErrors(['email']);
    }

    // --- Confirm: success ---

    public function test_the_right_code_resets_only_the_dashboard_password_and_dashboard_tokens(): void
    {
        $account = $this->activeAccount();
        $mobilePasswordHash = $account->user->password;
        $dashboardToken = $this->dashboardToken($account);
        $mobileToken = $this->mobileToken($account->user);

        DB::table('password_reset_tokens')->insert([
            'email' => $account->email,
            'otp' => '123456',
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
        ]);

        $code = $this->issueCode($account);

        $this->confirm($account->email, $code)->assertOk()->assertExactJson(['message' => self::CONFIRM_OK]);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertNotNull($account->fresh()->password_set_at);
        $this->assertSame($mobilePasswordHash, $account->user->fresh()->password);
        $this->assertNull($this->codeRow($account));

        $this->freshRequest()->withToken($dashboardToken)->getJson('/api/v1/organization/me')->assertUnauthorized();
        $this->freshRequest()->withToken($mobileToken)->getJson('/api/v1/user/current-user')->assertOk();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $account->email, 'otp' => '123456']);

        $this->freshRequest()->postJson('/api/v1/organization/auth/login', ['email' => $account->email, 'password' => self::NEW_PASSWORD])->assertOk();
        $this->freshRequest()->postJson('/api/v1/organization/auth/login', ['email' => $account->email, 'password' => $this->dashboardPassword])->assertUnauthorized();
    }

    public function test_a_used_code_cannot_be_used_again(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $this->confirm($account->email, $code)->assertOk();

        $this->assertGenericFailure($this->confirm($account->email, $code, 'Yet-Another-Pass-789!'));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
    }

    public function test_the_audit_entry_for_a_successful_reset_records_the_method_and_no_code(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $this->confirm($account->email, $code)->assertOk();

        $entry = OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_PASSWORD_RESET->value)->latest('id')->first();

        $this->assertNotNull($entry);
        $this->assertSame(['method' => 'code'], $entry->metadata);
        $this->assertSame($account->user_id, $entry->actor_user_id);
    }

    public function test_the_sent_audit_entry_holds_only_the_expiry(): void
    {
        $account = $this->activeAccount();
        $this->issueCode($account);

        $entry = OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_SENT->value)->first();

        $this->assertNotNull($entry);
        $this->assertSame(['expires_in_minutes' => 10], $entry->metadata);
        $this->assertSame('organization_dashboard.reset_code_sent', $entry->action instanceof AuditAction ? $entry->action->value : $entry->action);
    }

    // --- Confirm: failures ---

    public function test_every_code_failure_gives_the_same_response(): void
    {
        $active = $this->activeAccount();
        $code = $this->issueCode($active);

        $disabled = $this->activeAccount();
        $disabledCode = $this->issueCode($disabled);
        $disabled->forceFill(['disabled_at' => now()])->save();

        $pending = $this->pendingAccount();
        $neverRequested = $this->activeAccount();

        $this->assertGenericFailure($this->confirm('nobody@example.com', $code));
        $this->assertGenericFailure($this->confirm($pending->email, $code));
        $this->assertGenericFailure($this->confirm($neverRequested->email, $code));
        $this->assertGenericFailure($this->confirm($disabled->email, $disabledCode));
        $this->assertGenericFailure($this->confirm($active->email, $this->wrongCodeFor($code)));

        $this->assertTrue(Hash::check($this->dashboardPassword, $active->fresh()->password));
    }

    public function test_an_expired_code_fails_and_is_removed(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $this->travel(11)->minutes();

        $this->assertGenericFailure($this->confirm($account->email, $code));
        $this->assertNull($this->codeRow($account));
    }

    public function test_the_expiry_follows_the_configured_lifetime(): void
    {
        config(['organization.dashboard.reset_code_ttl_minutes' => 3]);
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $this->assertSame(3, $this->lastCodeMail($account)->expiresInMinutes);

        $this->travel(4)->minutes();

        $this->assertGenericFailure($this->confirm($account->email, $code));
    }

    // --- Attempts ---

    public function test_wrong_codes_are_counted_and_the_right_one_still_works_before_the_limit(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $wrong = $this->wrongCodeFor($code);

        foreach (range(1, 4) as $attempt) {
            $this->assertGenericFailure($this->confirm($account->email, $wrong));
            $this->assertSame($attempt, $this->codeRow($account)->failed_attempts);
        }

        $this->confirm($account->email, $code)->assertOk();
    }

    public function test_the_fifth_wrong_code_locks_it_and_the_right_code_no_longer_works(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $wrong = $this->wrongCodeFor($code);

        foreach (range(1, 5) as $ignored) {
            $this->assertGenericFailure($this->confirm($account->email, $wrong));
        }

        $this->assertNull($this->codeRow($account));
        $this->assertGenericFailure($this->confirm($account->email, $code));
        $this->assertTrue(Hash::check($this->dashboardPassword, $account->fresh()->password));

        $locked = OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_LOCKED->value)->get();

        $this->assertCount(1, $locked);
        $this->assertSame(['max_attempts' => 5], $locked->first()->metadata);
    }

    public function test_the_attempt_limit_follows_config(): void
    {
        config(['organization.dashboard.reset_code_max_attempts' => 2]);
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $wrong = $this->wrongCodeFor($code);

        $this->confirm($account->email, $wrong);
        $this->confirm($account->email, $wrong);

        $this->assertNull($this->codeRow($account));
    }

    public function test_a_new_code_starts_with_a_fresh_attempt_count(): void
    {
        $account = $this->activeAccount();
        $first = $this->issueCode($account);
        $this->confirm($account->email, $this->wrongCodeFor($first));
        $this->assertSame(1, $this->codeRow($account)->failed_attempts);

        $this->travel(61)->seconds();
        $this->issueCode($account);

        $this->assertSame(0, $this->codeRow($account)->failed_attempts);
    }

    public function test_a_recorded_wrong_code_returns_the_stored_count_not_the_copy_that_was_read(): void
    {
        $account = $this->activeAccount();
        $this->issueCode($account);
        $row = $this->codeRow($account);
        $repository = app(OrganizationDashboardResetCodeRepositoryInterface::class);

        // The stored count changes after this copy of the row was read.
        OrganizationDashboardResetCode::query()->whereKey($row->id)->update(['failed_attempts' => 3]);

        $this->assertSame(4, $repository->recordFailedAttempt($row));
        $this->assertSame(4, $this->codeRow($account)->failed_attempts);
    }

    public function test_recording_a_wrong_code_for_a_row_that_no_longer_exists_returns_null(): void
    {
        $account = $this->activeAccount();
        $this->issueCode($account);
        $row = $this->codeRow($account);
        $repository = app(OrganizationDashboardResetCodeRepositoryInterface::class);

        OrganizationDashboardResetCode::query()->whereKey($row->id)->delete();

        $this->assertNull($repository->recordFailedAttempt($row));
    }

    public function test_a_code_that_vanished_before_the_wrong_attempt_was_counted_writes_no_lock_audit_entry(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $spy = Mockery::mock(app(OrganizationDashboardResetCodeRepositoryInterface::class));
        $spy->shouldReceive('recordFailedAttempt')->once()->andReturn(null);
        $this->app->instance(OrganizationDashboardResetCodeRepositoryInterface::class, $spy);

        $this->assertGenericFailure($this->confirm($account->email, $this->wrongCodeFor($code)));

        $this->assertSame(0, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_LOCKED->value)->count());
        $this->assertNotNull($this->codeRow($account));
    }

    public function test_no_lock_audit_entry_is_written_when_another_request_already_removed_the_code(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $spy = Mockery::mock(app(OrganizationDashboardResetCodeRepositoryInterface::class));
        $spy->shouldReceive('recordFailedAttempt')->once()->andReturn(5);
        $spy->shouldReceive('deleteIssued')->once()->andReturn(0);
        $this->app->instance(OrganizationDashboardResetCodeRepositoryInterface::class, $spy);

        $this->assertGenericFailure($this->confirm($account->email, $this->wrongCodeFor($code)));

        $this->assertSame(0, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_LOCKED->value)->count());
    }

    public function test_format_and_password_errors_do_not_use_an_attempt(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $this->confirm($account->email, $code, 'short')->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->confirm($account->email, $code, self::NEW_PASSWORD, 'different')->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->confirm($account->email, 'abc123')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->confirm($account->email, '12345')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->confirm($account->email, '1234567')->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->postJson(self::CONFIRM, [])->assertUnprocessable()->assertJsonValidationErrors(['email', 'code', 'password']);

        $this->assertSame(0, $this->codeRow($account)->failed_attempts);
        $this->confirm($account->email, $code)->assertOk();
    }

    public function test_the_password_policy_is_the_same_as_the_link_reset(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        foreach (['alllowercase123!', 'ALLUPPERCASE123!', 'NoNumbersHere!!', 'NoSymbols12345A'] as $weak) {
            $this->confirm($account->email, $code, $weak)->assertUnprocessable()->assertJsonValidationErrors(['password']);
        }

        $this->confirm($account->email, $code)->assertOk();
    }

    // --- Link tokens and codes cancel each other ---

    public function test_a_code_reset_cancels_outstanding_link_tokens(): void
    {
        $account = $this->activeAccount();
        $linkToken = Password::broker('organization_dashboard')->createToken($account);
        $code = $this->issueCode($account);

        $this->confirm($account->email, $code)->assertOk();

        $this->assertDatabaseMissing('organization_dashboard_password_resets', ['email' => $account->email]);
        $this->postJson('/api/v1/organization/auth/reset-password', [
            'email' => $account->email,
            'token' => $linkToken,
            'password' => 'Yet-Another-Pass-789!',
            'password_confirmation' => 'Yet-Another-Pass-789!',
        ])->assertUnprocessable()->assertExactJson(['message' => 'This password link is invalid or has expired.']);
    }

    public function test_a_link_reset_cancels_the_outstanding_code(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $linkToken = Password::broker('organization_dashboard')->createToken($account);

        $this->postJson('/api/v1/organization/auth/reset-password', [
            'email' => $account->email,
            'token' => $linkToken,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $this->assertNull($this->codeRow($account));
        $this->assertGenericFailure($this->confirm($account->email, $code, 'Yet-Another-Pass-789!'));
    }

    // --- One reset endpoint for a code or a link token ---

    public function test_the_alias_paths_request_and_confirm_a_code(): void
    {
        $account = $this->activeAccount();

        $this->postJson('/api/v1/organization/auth/password-reset/request', ['email' => $account->email])
            ->assertOk()
            ->assertExactJson(['message' => self::REQUEST_OK]);
        $code = null;
        Mail::assertSent(OrganizationDashboardResetCodeMail::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->postJson('/api/v1/organization/auth/password-reset/confirm', [
            'email' => $account->email,
            'code' => $code,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();
    }

    public function test_a_link_token_is_accepted_on_the_alias_path(): void
    {
        $account = $this->activeAccount();

        $this->postJson('/api/v1/organization/auth/password-reset/confirm', [
            'email' => $account->email,
            'token' => Password::broker('organization_dashboard')->createToken($account),
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();
    }

    public function test_sending_both_a_code_and_a_token_is_rejected_without_using_an_attempt(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);
        $token = Password::broker('organization_dashboard')->createToken($account);

        foreach ([$code, $this->wrongCodeFor($code)] as $sent) {
            $this->postJson(self::CONFIRM, [
                'email' => $account->email,
                'code' => $sent,
                'token' => $token,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertUnprocessable()->assertJsonValidationErrors(['token']);
        }

        $this->assertSame(0, $this->codeRow($account)->failed_attempts);
        $this->confirm($account->email, $code)->assertOk();
    }

    public function test_sending_neither_a_code_nor_a_token_is_rejected(): void
    {
        $this->postJson(self::CONFIRM, [
            'email' => 'someone@example.com',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors(['code', 'token']);
    }

    public function test_the_confirm_paths_share_one_limit(): void
    {
        $body = [
            'email' => 'nobody@example.com',
            'code' => '123456',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ];

        foreach (range(1, 5) as $ignored) {
            $this->postJson(self::CONFIRM, $body)->assertUnprocessable();
            $this->postJson('/api/v1/organization/auth/password-reset/confirm', $body)->assertUnprocessable();
        }

        $this->postJson(self::CONFIRM, $body)->assertTooManyRequests();
        $this->postJson('/api/v1/organization/auth/password-reset/confirm', $body)->assertTooManyRequests();
    }

    // --- Verify first, then set the password (as in the mobile app) ---

    private function verifyOtp(string $email, string $otp): TestResponse
    {
        return $this->postJson('/api/v1/organization/auth/verify-otp', ['email' => $email, 'otp' => $otp]);
    }

    private function resetWithToken(string $email, string $resetToken): TestResponse
    {
        return $this->postJson(self::CONFIRM, [
            'email' => $email,
            'reset_token' => $resetToken,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    public function test_a_verified_code_gives_a_single_use_reset_token(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        $resetToken = $this->verifyOtp($account->email, $code)->assertOk()->json('reset_token');

        $this->assertNotSame($resetToken, $this->codeRow($account)->code_hash);
        $this->assertGenericFailure($this->confirm($account->email, $code));
        $this->resetWithToken($account->email, $resetToken)->assertOk()->assertExactJson(['message' => self::CONFIRM_OK]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertGenericFailure($this->resetWithToken($account->email, $resetToken));
    }

    public function test_wrong_codes_at_verify_lock_the_code(): void
    {
        $account = $this->activeAccount();
        $code = $this->issueCode($account);

        foreach (range(1, 5) as $ignored) {
            $this->assertGenericFailure($this->verifyOtp($account->email, $this->wrongCodeFor($code)));
        }

        $this->assertNull($this->codeRow($account));
        $this->assertGenericFailure($this->verifyOtp($account->email, $code));
    }

    public function test_a_wrong_reset_token_does_not_cancel_the_real_one(): void
    {
        $account = $this->activeAccount();
        $resetToken = $this->verifyOtp($account->email, $this->issueCode($account))->json('reset_token');

        foreach (range(1, 6) as $ignored) {
            $this->assertGenericFailure($this->resetWithToken($account->email, 'not-the-token'));
        }

        $this->resetWithToken($account->email, $resetToken)->assertOk();
    }

    public function test_a_reset_token_expires_after_fifteen_minutes(): void
    {
        $account = $this->activeAccount();
        $resetToken = $this->verifyOtp($account->email, $this->issueCode($account))->json('reset_token');

        $this->travel(16)->minutes();

        $this->assertGenericFailure($this->resetWithToken($account->email, $resetToken));
    }

    public function test_a_reset_token_cannot_be_sent_with_a_code(): void
    {
        $this->postJson(self::CONFIRM, [
            'email' => 'someone@example.com',
            'reset_token' => 'anything',
            'code' => '123456',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }

    // --- Mailer guard ---

    public static function unsafeMailers(): array
    {
        return [
            'log' => ['log'],
            'array' => ['array'],
            'failover that ends in log' => ['failover'],
        ];
    }

    #[DataProvider('unsafeMailers')]
    public function test_by_default_no_code_is_issued_through_a_log_or_array_mailer(string $mailer): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => $mailer, 'organization.dashboard.reset_code_allow_log_mailer' => false]);
        $account = $this->activeAccount();

        $this->requestCode($account->email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

        Mail::assertNothingSent();
        $this->assertNull($this->codeRow($account));
        $this->assertSame(0, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_SENT->value)->count());
        $this->assertTrue(collect($this->logs)->contains(fn (string $entry) => str_contains($entry, 'Password reset codes are not issued')));
    }

    public function test_staging_is_guarded_like_production(): void
    {
        $this->app['env'] = 'staging';
        config(['mail.default' => 'log', 'organization.dashboard.reset_code_allow_log_mailer' => false]);
        $account = $this->activeAccount();

        $this->requestCode($account->email)->assertOk();

        $this->assertNull($this->codeRow($account));
        Mail::assertNothingSent();
    }

    #[DataProvider('unsafeMailers')]
    public function test_the_environment_name_alone_does_not_allow_a_log_or_array_mailer(string $mailer): void
    {
        foreach (['local', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            config(['mail.default' => $mailer, 'organization.dashboard.reset_code_allow_log_mailer' => false]);
            $account = $this->activeAccount();

            $this->requestCode($account->email)->assertOk();

            $this->assertNull($this->codeRow($account), "{$environment} / {$mailer}");
        }

        Mail::assertNothingSent();
    }

    #[DataProvider('unsafeMailers')]
    public function test_production_and_staging_refuse_a_log_or_array_mailer_even_with_the_opt_in_on(string $mailer): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;
            config(['mail.default' => $mailer, 'organization.dashboard.reset_code_allow_log_mailer' => true]);
            $account = $this->activeAccount();

            $this->requestCode($account->email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

            $this->assertNull($this->codeRow($account), "{$environment} / {$mailer}");
        }

        Mail::assertNothingSent();
    }

    #[DataProvider('unsafeMailers')]
    public function test_the_explicit_opt_in_allows_a_log_or_array_mailer(string $mailer): void
    {
        config(['mail.default' => $mailer, 'organization.dashboard.reset_code_allow_log_mailer' => true]);
        $account = $this->activeAccount();

        $this->requestCode($account->email)->assertOk();

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 1);
        $this->assertNotNull($this->codeRow($account));
    }

    public function test_a_real_mailer_is_allowed_without_the_opt_in(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'smtp', 'organization.dashboard.reset_code_allow_log_mailer' => false]);
        $account = $this->activeAccount();

        $this->requestCode($account->email)->assertOk();

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 1);
        $this->assertNotNull($this->codeRow($account));
    }

    public function test_the_guard_covers_codes_only_and_setup_emails_still_send(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'log', 'organization.dashboard.reset_code_allow_log_mailer' => false]);
        $pending = $this->pendingAccount();
        $active = $this->activeAccount();

        $this->requestCode($pending->email)->assertOk();
        $this->requestCode($active->email)->assertOk();

        Mail::assertSent(OrganizationDashboardPasswordMail::class, fn ($mail) => $mail->hasTo($pending->email) && $mail->isSetup);
        Mail::assertSentCount(1);
        Mail::assertNotSent(OrganizationDashboardResetCodeMail::class);
    }

    // --- Mail failure and stale emails ---

    public function test_a_failed_send_removes_the_code_without_an_audit_entry_or_a_leak(): void
    {
        $account = $this->activeAccount();
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('smtp down'));

        $this->requestCode($account->email)->assertOk()->assertExactJson(['message' => self::REQUEST_OK]);

        $this->assertNull($this->codeRow($account));
        $this->assertSame(0, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_SENT->value)->count());
        $this->assertTrue(collect($this->logs)->contains(fn (string $entry) => str_contains($entry, 'smtp down')));
    }

    public function test_a_failed_send_never_deletes_a_newer_code(): void
    {
        $account = $this->activeAccount();
        $newerRowId = null;

        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andReturnUsing(function () use ($account, &$newerRowId) {
            // While this email is being sent, another request issues a newer code.
            $this->travel(61)->seconds();
            app(OrganizationDashboardResetCodeService::class)->issue($account);
            $newerRowId = $this->codeRow($account)->id;

            throw new RuntimeException('smtp down');
        });

        $this->requestCode($account->email)->assertOk();

        $this->assertNotNull($newerRowId);
        $this->assertSame($newerRowId, $this->codeRow($account)?->id);
        $this->assertSame(1, OrganizationDashboardResetCode::query()->where('account_id', $account->id)->count());
    }

    public function test_an_older_code_is_not_emailed_once_a_newer_one_exists(): void
    {
        $account = $this->activeAccount();
        $service = app(OrganizationDashboardResetCodeService::class);

        $older = $service->issue($account);
        $this->travel(61)->seconds();
        $newer = $service->issue($account);

        $this->assertNotNull($older);
        $this->assertNotNull($newer);

        $this->assertFalse($service->sendIssued($account, $older, now(), null));
        Mail::assertNothingSent();
        $this->assertSame(0, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_SENT->value)->count());

        $this->assertTrue($service->sendIssued($account, $newer, now(), null));
        Mail::assertSent(OrganizationDashboardResetCodeMail::class, fn ($mail) => $mail->code === $newer->reveal());
        Mail::assertSent(OrganizationDashboardResetCodeMail::class, 1);
        $this->assertSame(1, OrganizationAuditLog::query()->where('action', AuditAction::DASHBOARD_RESET_CODE_SENT->value)->count());
    }

    public function test_issue_inside_the_cooldown_returns_nothing(): void
    {
        $account = $this->activeAccount();
        $service = app(OrganizationDashboardResetCodeService::class);

        $this->assertNotNull($service->issue($account));
        $this->assertNull($service->issue($account));
        $this->assertSame(1, OrganizationDashboardResetCode::query()->count());
    }

    public function test_the_resend_cooldown_follows_config(): void
    {
        config(['organization.dashboard.reset_code_resend_seconds' => 0]);
        $account = $this->activeAccount();
        $service = app(OrganizationDashboardResetCodeService::class);

        $this->assertNotNull($service->issue($account));
        $this->assertNotNull($service->issue($account));
    }

    // --- Transaction and connection ---

    public function test_a_failure_part_way_through_a_reset_rolls_everything_back(): void
    {
        $account = $this->activeAccount();
        $dashboardToken = $this->dashboardToken($account);
        $linkToken = Password::broker('organization_dashboard')->createToken($account);
        $code = $this->issueCode($account);

        $this->mock(AuditLogger::class, fn ($mock) => $mock->shouldReceive('record')->andThrow(new RuntimeException('audit down')));

        $this->confirm($account->email, $code)->assertStatus(500);

        $this->assertTrue(Hash::check($this->dashboardPassword, $account->fresh()->password));
        $this->assertNotNull($this->codeRow($account));
        $this->assertSame(0, $this->codeRow($account)->failed_attempts);
        $this->assertDatabaseHas('organization_dashboard_password_resets', ['email' => $account->email]);
        $this->freshRequest()->withToken($dashboardToken)->getJson('/api/v1/organization/me')->assertOk();
        $this->assertTrue(Password::broker('organization_dashboard')->tokenExists($account, $linkToken));
    }

    public function test_the_whole_reset_runs_in_one_transaction_on_the_default_connection(): void
    {
        $account = $this->activeAccount();
        Password::broker('organization_dashboard')->createToken($account);
        $code = $this->issueCode($account);
        $baseline = DB::transactionLevel();
        $seen = [];

        DB::listen(function ($query) use (&$seen) {
            $sql = strtolower($query->sql);

            foreach ([
                'password' => 'update "organization_dashboard_accounts"',
                'tokens' => 'delete from "personal_access_tokens"',
                'code' => 'delete from "organization_dashboard_reset_codes"',
                'link' => 'delete from "organization_dashboard_password_resets"',
            ] as $label => $needle) {
                if (str_contains($sql, $needle)) {
                    $seen[$label] = [$query->connectionName, DB::transactionLevel()];
                }
            }
        });

        $this->confirm($account->email, $code)->assertOk();

        $this->assertEqualsCanonicalizing(['password', 'tokens', 'code', 'link'], array_keys($seen));

        foreach ($seen as $label => [$connection, $level]) {
            $this->assertSame(config('database.default'), $connection, $label);
            $this->assertGreaterThan($baseline, $level, $label);
            $this->assertSame($seen['password'][1], $level, $label);
        }
    }

    // --- Secrecy ---

    public function test_the_code_never_appears_in_responses_logs_or_audit_entries(): void
    {
        $account = $this->activeAccount();
        $sentResponse = $this->requestCode($account->email)->assertOk();
        $code = $this->lastCodeMail($account)->code;
        $wrong = $this->wrongCodeFor($code);

        $responses = [$sentResponse->getContent()];

        foreach (range(1, 5) as $ignored) {
            $responses[] = $this->confirm($account->email, $wrong)->getContent();
        }

        foreach ($responses as $body) {
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)'.$code.'(?!\d)/', $body);
        }

        $this->assertNoCodeInLogs($code);

        foreach (OrganizationAuditLog::query()->get() as $entry) {
            $this->assertArrayNotHasKey('code', (array) $entry->metadata);
            $this->assertArrayNotHasKey('code_hash', (array) $entry->metadata);
        }
    }

    // --- Rate limits ---

    public function test_a_request_is_limited_to_five_an_hour_for_one_email_and_address(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->requestCode('nobody@example.com')->assertOk();
        }

        $this->requestCode('nobody@example.com')->assertTooManyRequests();
    }

    public function test_a_request_is_limited_to_twenty_an_hour_per_address(): void
    {
        foreach (range(1, 20) as $i) {
            $this->requestCode("person{$i}@example.com")->assertOk();
        }

        $this->requestCode('person21@example.com')->assertTooManyRequests();
    }

    public function test_a_request_is_limited_to_ten_an_hour_per_email_whatever_the_address(): void
    {
        foreach (range(1, 10) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->requestCode('nobody@example.com')->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->requestCode('nobody@example.com')->assertTooManyRequests();
    }

    public function test_confirm_is_limited_to_ten_a_minute_for_one_email_and_address(): void
    {
        foreach (range(1, 10) as $ignored) {
            $this->confirm('nobody@example.com', '123456')->assertUnprocessable();
        }

        $this->confirm('nobody@example.com', '123456')->assertTooManyRequests();
    }

    public function test_confirm_is_limited_to_ten_a_minute_per_address(): void
    {
        foreach (range(1, 10) as $i) {
            $this->confirm("person{$i}@example.com", '123456')->assertUnprocessable();
        }

        $this->confirm('person11@example.com', '123456')->assertTooManyRequests();
    }

    public function test_confirm_is_limited_to_thirty_an_hour_per_email_whatever_the_address(): void
    {
        foreach (range(1, 30) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.'.$i])->confirm('nobody@example.com', '123456')->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.99'])->confirm('nobody@example.com', '123456')->assertTooManyRequests();
    }

    public function test_the_throttle_does_not_reveal_whether_the_account_exists(): void
    {
        $account = $this->activeAccount();

        foreach (range(1, 5) as $ignored) {
            $this->requestCode($account->email)->assertOk();
        }

        $known = $this->requestCode($account->email);

        foreach (range(1, 5) as $ignored) {
            $this->requestCode('nobody@example.com')->assertOk();
        }

        $unknown = $this->requestCode('nobody@example.com');

        $known->assertTooManyRequests();
        $unknown->assertTooManyRequests();
        $this->assertSame($known->json(), $unknown->json());
    }

    // --- Schema ---

    public function test_the_table_has_the_named_unique_index_and_cascading_foreign_key(): void
    {
        $index = DB::selectOne("select indexdef from pg_indexes where indexname = 'org_dash_reset_codes_account_unique'");
        $foreignKey = DB::selectOne("select confdeltype, confrelid::regclass::text as target from pg_constraint where conname = 'org_dash_reset_codes_account_fk'");

        $this->assertNotNull($index);
        $this->assertStringContainsString('UNIQUE', $index->indexdef);
        $this->assertNotNull($foreignKey);
        $this->assertSame('c', $foreignKey->confdeltype);
        $this->assertSame('organization_dashboard_accounts', $foreignKey->target);
    }

    public function test_deleting_an_account_deletes_its_code(): void
    {
        $account = $this->activeAccount();
        $this->issueCode($account);

        $account->delete();

        $this->assertSame(0, OrganizationDashboardResetCode::query()->count());
    }

    public function test_the_migration_can_be_rolled_back_and_run_again(): void
    {
        $migration = require app_path('Organization/Database/Migrations/2026_12_02_000001_create_organization_dashboard_reset_codes_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('organization_dashboard_reset_codes'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('organization_dashboard_reset_codes'));
    }
}
