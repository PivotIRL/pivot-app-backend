<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Mail\OrganizationSignInDetailsMail;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Organization\Concerns\PreventsDatabaseAccess;
use Tests\TestCase;

/**
 * The sign-in details Mailable and its three views. No database is used.
 * The password below is a made-up sample, not a real credential.
 */
class OrganizationSignInDetailsMailTest extends TestCase
{
    use PreventsDatabaseAccess;

    private const PASSWORD = 'Kx7mP2vNq9wR4t';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventDatabaseAccess();

        config([
            'organization.dashboard.url' => 'https://dashboard.pivot.test',
            'organization.mail.support_email' => 'help@pivot.test',
            'organization.mail.help_url' => null,
            'organization.mail.privacy_url' => null,
            'organization.mail.terms_url' => null,
            'organization.mail.timezone' => 'Asia/Colombo',
            'organization.mail.app_store_url' => 'https://apps.apple.test/app/pivot',
            'organization.mail.play_store_url' => 'https://play.google.test/store/pivot',
        ]);
    }

    public static function dashboardRoles(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, 'Owner'],
            'admin' => [OrganizationRole::ORG_ADMIN, 'Admin'],
            'analyst' => [OrganizationRole::ORG_ANALYST, 'Analyst'],
        ];
    }

    private function mailFor(
        OrganizationRole $role = OrganizationRole::ORG_MEMBER,
        string $userName = 'Sarah Perera',
        string $organizationName = 'Acme Health',
        ?Carbon $sentAt = null,
    ): OrganizationSignInDetailsMail {
        return new OrganizationSignInDetailsMail(
            user: new User(['name' => $userName]),
            email: 'sarah@acmehealth.com',
            password: self::PASSWORD,
            organizationName: $organizationName,
            role: $role,
            sentAt: $sentAt ?? Carbon::parse('2026-12-01 09:02:00', 'UTC'),
        );
    }

    // --- Which email each role gets ---

    public function test_a_member_gets_the_app_email(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);
        $content = $mail->content();

        $this->assertSame('emails.organization-sign-in-details-app', $content->view);
        $this->assertSame('emails.organization-sign-in-details-text', $content->text);
        $this->assertFalse($mail->isDashboard);
        $this->assertNull($mail->signInUrl);
        $this->assertSame('Welcome to Pivot: your sign-in details', $mail->envelope()->subject);
    }

    #[DataProvider('dashboardRoles')]
    public function test_every_other_role_gets_the_dashboard_email(OrganizationRole $role, string $label): void
    {
        $mail = $this->mailFor($role);
        $content = $mail->content();

        $this->assertSame('emails.organization-sign-in-details-dashboard', $content->view);
        $this->assertSame('emails.organization-sign-in-details-text', $content->text);
        $this->assertTrue($mail->isDashboard);
        $this->assertSame($label, $mail->roleLabel);
        $this->assertSame('https://dashboard.pivot.test/login', $mail->signInUrl);
        $this->assertSame('Your Pivot for Organizations dashboard sign-in details', $mail->envelope()->subject);
    }

    public function test_the_dashboard_sign_in_link_ignores_a_trailing_slash(): void
    {
        config(['organization.dashboard.url' => 'https://dashboard.pivot.test/']);

        $this->assertSame('https://dashboard.pivot.test/login', $this->mailFor(OrganizationRole::ORG_ADMIN)->signInUrl);
    }

    #[DataProvider('dashboardRoles')]
    public function test_a_dashboard_role_needs_the_dashboard_url_but_a_member_does_not(OrganizationRole $role): void
    {
        config(['organization.dashboard.url' => null]);

        $this->assertNull($this->mailFor(OrganizationRole::ORG_MEMBER)->signInUrl);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ORGANIZATION_DASHBOARD_URL is not configured.');

        $this->mailFor($role);
    }

    // --- Values in the HTML email ---

    public function test_the_app_email_shows_the_details_and_the_store_links(): void
    {
        $html = $this->mailFor(OrganizationRole::ORG_MEMBER)->render();

        $this->assertStringContainsString('Welcome to Pivot', $html);
        $this->assertStringContainsString('Hi Sarah,', $html);
        $this->assertStringContainsString('Acme Health', $html);
        $this->assertStringContainsString('sarah@acmehealth.com', $html);
        $this->assertStringContainsString(self::PASSWORD, $html);
        $this->assertStringContainsString('You can change it later inside the Pivot app', $html);
        $this->assertStringContainsString('href="https://apps.apple.test/app/pivot"', $html);
        $this->assertStringContainsString('href="https://play.google.test/store/pivot"', $html);
        $this->assertStringContainsString('Download on the', $html);
        $this->assertStringContainsString('Get it on', $html);
        $this->assertStringNotContainsString('https://dashboard.pivot.test/login', $html);
        $this->assertStringNotContainsString('Sign in to the dashboard', $html);
    }

    public function test_the_store_links_come_from_config(): void
    {
        config([
            'organization.mail.app_store_url' => 'https://apps.apple.test/other',
            'organization.mail.play_store_url' => 'https://play.google.test/other',
        ]);

        $html = $this->mailFor(OrganizationRole::ORG_MEMBER)->render();

        $this->assertStringContainsString('href="https://apps.apple.test/other"', $html);
        $this->assertStringContainsString('href="https://play.google.test/other"', $html);
        $this->assertStringNotContainsString('https://apps.apple.test/app/pivot', $html);
    }

    #[DataProvider('dashboardRoles')]
    public function test_the_dashboard_email_shows_the_role_and_sign_in_button(OrganizationRole $role, string $label): void
    {
        $html = $this->mailFor($role)->render();

        $this->assertStringContainsString('Your dashboard sign-in details', $html);
        $this->assertStringContainsString('Hi Sarah,', $html);
        $this->assertStringContainsString(">{$label}</strong>", $html);
        $this->assertStringContainsString('Acme Health', $html);
        $this->assertStringContainsString('sarah@acmehealth.com', $html);
        $this->assertStringContainsString(self::PASSWORD, $html);
        $this->assertStringContainsString('Your Pivot app password stays the same.', $html);
        $this->assertStringContainsString('href="https://dashboard.pivot.test/login"', $html);
        $this->assertStringContainsString('Sign in to the dashboard', $html);
        $this->assertStringNotContainsString('apps.apple.test', $html);
        $this->assertStringNotContainsString('play.google.test', $html);
    }

    public function test_both_html_emails_use_the_shared_layout_and_credentials_box(): void
    {
        foreach ([OrganizationRole::ORG_MEMBER, OrganizationRole::ORG_ADMIN] as $role) {
            $html = $this->mailFor($role)->render();

            $this->assertStringContainsString('max-width:560px', $html);
            $this->assertStringContainsString('Pivot for Organizations', $html);
            $this->assertStringContainsString('>Email</p>', $html);
            $this->assertStringContainsString('>Password</p>', $html);
            $this->assertStringContainsString('Keep your password private.', $html);
        }
    }

    // --- Password and subject ---

    public function test_the_password_is_in_every_body_but_never_in_the_subject(): void
    {
        foreach ([OrganizationRole::ORG_MEMBER, OrganizationRole::ORG_OWNER, OrganizationRole::ORG_ANALYST] as $role) {
            $mail = $this->mailFor($role);

            $this->assertStringNotContainsString(self::PASSWORD, $mail->envelope()->subject);
            $this->assertStringContainsString(self::PASSWORD, $mail->render());
            $mail->assertSeeInText('Password: '.self::PASSWORD);
        }
    }

    // --- Missing store links ---

    public function test_without_any_store_url_the_app_email_has_no_store_block(): void
    {
        config(['organization.mail.app_store_url' => null, 'organization.mail.play_store_url' => null]);

        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);
        $html = $mail->render();

        $this->assertStringNotContainsString("Don't have the Pivot app yet?", $html);
        $this->assertStringNotContainsString('>App Store<', $html);
        $this->assertStringNotContainsString('>Google Play<', $html);
        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringContainsString(self::PASSWORD, $html);

        $mail->assertDontSeeInText("Don't have the Pivot app yet?");
        $mail->assertDontSeeInText('App Store:');
        $mail->assertDontSeeInText('Google Play:');
        $mail->assertSeeInText('Password: '.self::PASSWORD);
    }

    public function test_an_empty_string_counts_as_a_missing_store_url(): void
    {
        config(['organization.mail.app_store_url' => '', 'organization.mail.play_store_url' => '']);

        $html = $this->mailFor(OrganizationRole::ORG_MEMBER)->render();

        $this->assertStringNotContainsString('>App Store<', $html);
        $this->assertStringNotContainsString('href=""', $html);
    }

    public function test_with_only_the_app_store_url_only_that_button_and_line_show(): void
    {
        config(['organization.mail.play_store_url' => null]);

        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);
        $html = $mail->render();

        $this->assertStringContainsString("Don't have the Pivot app yet?", $html);
        $this->assertStringContainsString('href="https://apps.apple.test/app/pivot"', $html);
        $this->assertStringNotContainsString('>Google Play<', $html);
        $this->assertStringNotContainsString('href=""', $html);

        $mail->assertSeeInText("Don't have the Pivot app yet?");
        $mail->assertSeeInText('App Store: https://apps.apple.test/app/pivot');
        $mail->assertDontSeeInText('Google Play:');
    }

    public function test_with_only_the_google_play_url_only_that_button_and_line_show(): void
    {
        config(['organization.mail.app_store_url' => null]);

        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);
        $html = $mail->render();

        $this->assertStringContainsString("Don't have the Pivot app yet?", $html);
        $this->assertStringContainsString('href="https://play.google.test/store/pivot"', $html);
        $this->assertStringNotContainsString('>App Store<', $html);
        $this->assertStringNotContainsString('href=""', $html);

        $mail->assertSeeInText('Google Play: https://play.google.test/store/pivot');
        $mail->assertDontSeeInText('App Store:');
    }

    public function test_store_urls_do_not_affect_the_dashboard_email(): void
    {
        config(['organization.mail.app_store_url' => null, 'organization.mail.play_store_url' => null]);

        $mail = $this->mailFor(OrganizationRole::ORG_ADMIN);

        $this->assertStringContainsString('Sign in to the dashboard', $mail->render());
        $mail->assertSeeInText('Sign in: https://dashboard.pivot.test/login');
    }

    // --- Sent-at time zone ---

    public function test_the_sent_time_is_shown_in_the_configured_time_zone(): void
    {
        $mail = $this->mailFor();

        $this->assertStringContainsString('1 Dec 2026, 14:32 +0530', $mail->render());
        $mail->assertSeeInText('1 Dec 2026, 14:32 +0530');
    }

    public function test_the_sent_time_follows_a_changed_time_zone(): void
    {
        config(['organization.mail.timezone' => 'UTC']);
        $this->assertStringContainsString('1 Dec 2026, 09:02 UTC', $this->mailFor()->render());

        config(['organization.mail.timezone' => 'America/New_York']);
        $this->assertStringContainsString('1 Dec 2026, 04:02 EST', $this->mailFor()->render());
    }

    public function test_formatting_the_time_does_not_change_the_given_date(): void
    {
        $sentAt = Carbon::parse('2026-12-01 09:02:00', 'UTC');

        $this->mailFor(sentAt: $sentAt)->render();

        $this->assertSame('UTC', $sentAt->timezoneName);
        $this->assertSame('09:02', $sentAt->format('H:i'));
    }

    // --- Footer ---

    public function test_the_footer_shows_the_support_email_and_hides_links_with_no_url(): void
    {
        $html = $this->mailFor()->render();

        $this->assertStringContainsString('href="mailto:help@pivot.test"', $html);
        $this->assertStringNotContainsString('Help centre', $html);
        $this->assertStringNotContainsString('>Privacy</a>', $html);
        $this->assertStringNotContainsString('>Terms</a>', $html);
        $this->mailFor()->assertSeeInText('Need help? help@pivot.test');
    }

    public function test_footer_links_show_when_their_urls_are_set(): void
    {
        config([
            'organization.mail.help_url' => 'https://pivot.test/help',
            'organization.mail.privacy_url' => 'https://pivot.test/privacy',
            'organization.mail.terms_url' => 'https://pivot.test/terms',
        ]);

        $html = $this->mailFor(OrganizationRole::ORG_ADMIN)->render();

        $this->assertStringContainsString('>Help centre</a>', $html);
        $this->assertStringContainsString('>Privacy</a>', $html);
        $this->assertStringContainsString('>Terms</a>', $html);
    }

    // --- Plain-text email ---

    public function test_the_app_text_email_has_the_same_essentials(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);

        $mail->assertSeeInText('Hi Sarah,');
        $mail->assertSeeInText('Acme Health has given you access to Pivot.');
        $mail->assertSeeInText('Email: sarah@acmehealth.com');
        $mail->assertSeeInText('Password: '.self::PASSWORD);
        $mail->assertSeeInText('You can change it later inside the Pivot app.');
        $mail->assertSeeInText('App Store: https://apps.apple.test/app/pivot');
        $mail->assertSeeInText('Google Play: https://play.google.test/store/pivot');
        $mail->assertSeeInText('Keep your password private.');
        $mail->assertSeeInText('Sent to sarah@acmehealth.com');
        $mail->assertDontSeeInText('Sign in: https://dashboard.pivot.test/login');
    }

    #[DataProvider('dashboardRoles')]
    public function test_the_dashboard_text_email_has_the_same_essentials(OrganizationRole $role, string $label): void
    {
        $mail = $this->mailFor($role);

        $mail->assertSeeInText("You now have {$label} access to Acme Health on Pivot for Organizations.");
        $mail->assertSeeInText('Email: sarah@acmehealth.com');
        $mail->assertSeeInText('Password: '.self::PASSWORD);
        $mail->assertSeeInText('Your Pivot app password stays the same.');
        $mail->assertSeeInText('Sign in: https://dashboard.pivot.test/login');
        $mail->assertDontSeeInText('App Store:');
    }

    public function test_the_text_email_prints_apostrophes_and_ampersands_as_written(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_ADMIN, "O'Brien Sean", 'Smith & Co');

        $mail->assertSeeInText("Hi O'Brien,");
        $mail->assertSeeInText('access to Smith & Co on Pivot for Organizations');
        $mail->assertDontSeeInText('&#039;');
        $mail->assertDontSeeInText('&amp;');
    }

    public function test_the_html_email_still_escapes_those_values(): void
    {
        $html = $this->mailFor(OrganizationRole::ORG_ADMIN, "O'Brien Sean", 'Smith & Co <b>Ltd</b>')->render();

        $this->assertStringContainsString('Hi O&#039;Brien,', $html);
        $this->assertStringContainsString('Smith &amp; Co &lt;b&gt;Ltd&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Ltd</b>', $html);
    }

    public function test_the_text_email_collapses_line_breaks_and_prints_markup_literally(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER, "Sean\r\nBcc: x@evil.test", "Smith & Co\nFAKE LINE <b>bold</b>");

        $mail->assertSeeInText('Hi Sean Bcc:,');
        $mail->assertSeeInText('Smith & Co FAKE LINE <b>bold</b> has given you access to Pivot.');
        $mail->assertDontSeeInText("\nBcc:");
        $mail->assertDontSeeInText("\r");
        $mail->assertDontSeeInText("\nFAKE LINE");
    }

    // --- Never queued ---

    public function test_it_is_not_a_queued_mailable(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, $this->mailFor());
    }

    public function test_queue_and_later_are_rejected(): void
    {
        $mail = $this->mailFor();
        $queue = $this->app->make(QueueFactory::class);

        try {
            $mail->queue($queue);
            $this->fail('queue() should be rejected.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('must not be queued', $e->getMessage());
        }

        try {
            $mail->later(60, $queue);
            $this->fail('later() should be rejected.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('must not be queued', $e->getMessage());
        }
    }

    public function test_the_mail_facade_cannot_queue_it_either(): void
    {
        $this->expectException(LogicException::class);

        Mail::to('sarah@acmehealth.com')->queue($this->mailFor());
    }

    public function test_the_mail_facade_cannot_delay_it_either(): void
    {
        $this->expectException(LogicException::class);

        Mail::to('sarah@acmehealth.com')->later(60, $this->mailFor());
    }

    public function test_it_can_be_sent_straight_away(): void
    {
        Mail::fake();

        Mail::to('sarah@acmehealth.com')->send($this->mailFor());

        Mail::assertSent(OrganizationSignInDetailsMail::class, fn ($mail) => $mail->hasTo('sarah@acmehealth.com'));
        Mail::assertNotQueued(OrganizationSignInDetailsMail::class);
    }

    // --- Logo ---

    public function test_the_dashboard_sign_in_email_is_sent_with_the_logo_embedded_as_an_inline_image(): void
    {
        config(['organization.mail.logo_url' => null]);

        $this->mailFor(OrganizationRole::ORG_ADMIN)->to('sarah@acmehealth.com')->from('no-reply@pivot.test')->send(Mail::mailer('array'));

        $raw = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->toString();

        $this->assertSame(1, preg_match('/^Content-ID: <([^>]+)>/mi', $raw, $match));
        $this->assertStringContainsString('Content-Disposition: inline', $raw);
        $this->assertStringContainsString('Content-Type: image/', $raw);
        // The HTML part is quoted-printable; decode it so a soft line break cannot split the reference.
        $this->assertStringContainsString('src="cid:'.$match[1].'"', quoted_printable_decode($raw));
    }

    public function test_the_dashboard_sign_in_email_uses_the_logo_url_instead_when_one_is_set(): void
    {
        config(['organization.mail.logo_url' => 'https://cdn.example.com/logo.png']);

        $this->mailFor(OrganizationRole::ORG_ADMIN)->to('sarah@acmehealth.com')->from('no-reply@pivot.test')->send(Mail::mailer('array'));

        $raw = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->toString();

        $this->assertStringNotContainsString('Content-ID:', $raw);
        $this->assertStringContainsString('src="https://cdn.example.com/logo.png"', quoted_printable_decode($raw));
    }
}
