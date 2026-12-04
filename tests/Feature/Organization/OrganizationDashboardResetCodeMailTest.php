<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Organization\Mail\OrganizationDashboardResetCodeMail;
use App\Organization\Models\OrganizationDashboardAccount;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\Feature\Organization\Concerns\PreventsDatabaseAccess;
use Tests\TestCase;

/**
 * The password reset code Mailable and its two views. No database is used.
 * The code below is a made-up sample, not a real reset code.
 */
class OrganizationDashboardResetCodeMailTest extends TestCase
{
    use PreventsDatabaseAccess;

    private const CODE = '482916';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventDatabaseAccess();

        config([
            'organization.dashboard.reset_code_ttl_minutes' => 10,
            'organization.mail.support_email' => 'help@pivot.test',
            'organization.mail.help_url' => null,
            'organization.mail.privacy_url' => null,
            'organization.mail.terms_url' => null,
            'organization.mail.timezone' => 'Asia/Colombo',
        ]);
    }

    private function mailFor(
        string $userName = 'Sarah Perera',
        ?string $organizationName = 'Acme Health',
        ?Carbon $requestedAt = null,
        ?string $ipAddress = '203.0.113.7',
        ?string $device = null,
        ?string $location = null,
    ): OrganizationDashboardResetCodeMail {
        $account = new OrganizationDashboardAccount(['email' => 'sarah@acmehealth.com']);
        $account->setRelation('user', new User(['name' => $userName]));

        return new OrganizationDashboardResetCodeMail(
            account: $account,
            code: self::CODE,
            organizationName: $organizationName,
            requestedAt: $requestedAt ?? Carbon::parse('2026-12-01 09:02:00', 'UTC'),
            ipAddress: $ipAddress,
            device: $device,
            location: $location,
        );
    }

    // --- Views and subject ---

    public function test_it_uses_the_reset_code_views_and_subject(): void
    {
        $mail = $this->mailFor();
        $content = $mail->content();

        $this->assertSame('emails.organization-dashboard-reset-code', $content->view);
        $this->assertSame('emails.organization-dashboard-reset-code-text', $content->text);
        $this->assertSame('Your Pivot for Organizations password reset code', $mail->envelope()->subject);
    }

    public function test_the_code_is_in_both_bodies_but_never_in_the_subject(): void
    {
        $mail = $this->mailFor();

        $this->assertStringNotContainsString(self::CODE, $mail->envelope()->subject);
        $this->assertStringContainsString(self::CODE, $mail->render());
        $mail->assertSeeInText('Your code: '.self::CODE);
    }

    // --- Values in the HTML email ---

    public function test_the_html_email_shows_the_details(): void
    {
        $html = $this->mailFor()->render();

        $this->assertStringContainsString('Reset your password', $html);
        $this->assertStringContainsString('Hi Sarah,', $html);
        $this->assertStringContainsString('Acme Health', $html);
        $this->assertStringContainsString('staff account.', $html);
        $this->assertStringContainsString('Expires in 10 minutes · Can be used once', $html);
        $this->assertStringContainsString('Requested for', $html);
        $this->assertStringContainsString('sarah@acmehealth.com', $html);
        $this->assertStringContainsString("Didn't request this?", $html);
        $this->assertStringContainsString('Keep this code private.', $html);
    }

    public function test_it_uses_the_shared_layout(): void
    {
        $html = $this->mailFor()->render();

        $this->assertStringContainsString('max-width:560px', $html);
        $this->assertStringContainsString('Pivot for Organizations · Need help?', $html);
        $this->assertStringContainsString('Your code expires in 10 minutes. Never share it with anyone.', $html);
    }

    public function test_the_first_name_is_the_first_word_of_the_user_name(): void
    {
        $mail = $this->mailFor('  Sarah Anne Perera ');

        $this->assertSame('Sarah', $mail->firstName);
        $this->assertStringContainsString('Hi Sarah,', $mail->render());
    }

    // --- Expiry ---

    public function test_the_expiry_comes_from_config_in_every_place_it_is_shown(): void
    {
        config(['organization.dashboard.reset_code_ttl_minutes' => 15]);

        $mail = $this->mailFor();
        $html = $mail->render();

        $this->assertSame(15, $mail->expiresInMinutes);
        $this->assertStringContainsString('Your code expires in 15 minutes.', $html);
        $this->assertStringContainsString('Expires in 15 minutes', $html);
        $this->assertStringNotContainsString('10 minutes', $html);
        $mail->assertSeeInText('It expires in 15 minutes and can be used once.');
    }

    // --- Requested-at time zone and details ---

    public function test_the_requested_time_is_shown_in_the_configured_time_zone(): void
    {
        $mail = $this->mailFor();

        $this->assertStringContainsString('1 Dec 2026, 14:32 +0530', $mail->render());
        $mail->assertSeeInText('1 Dec 2026, 14:32 +0530');
    }

    public function test_the_requested_time_follows_a_changed_time_zone(): void
    {
        config(['organization.mail.timezone' => 'UTC']);
        $this->assertStringContainsString('1 Dec 2026, 09:02 UTC', $this->mailFor()->render());

        config(['organization.mail.timezone' => 'America/New_York']);
        $this->assertStringContainsString('1 Dec 2026, 04:02 EST', $this->mailFor()->render());
    }

    public function test_formatting_the_time_does_not_change_the_given_date(): void
    {
        $requestedAt = Carbon::parse('2026-12-01 09:02:00', 'UTC');

        $this->mailFor(requestedAt: $requestedAt)->render();

        $this->assertSame('UTC', $requestedAt->timezoneName);
        $this->assertSame('09:02', $requestedAt->format('H:i'));
    }

    public function test_request_details_are_joined_in_order_and_empty_ones_are_skipped(): void
    {
        $mail = $this->mailFor(ipAddress: '203.0.113.7', device: 'Chrome on macOS', location: 'Colombo, Sri Lanka');

        $this->assertStringContainsString('1 Dec 2026, 14:32 +0530 · Chrome on macOS · Colombo, Sri Lanka · 203.0.113.7', $mail->render());
        $mail->assertSeeInText('1 Dec 2026, 14:32 +0530 · Chrome on macOS · Colombo, Sri Lanka · 203.0.113.7');

        $ipOnly = $this->mailFor(ipAddress: '203.0.113.7');
        $ipOnly->assertSeeInText('1 Dec 2026, 14:32 +0530 · 203.0.113.7');
    }

    public function test_with_no_details_only_the_time_is_shown(): void
    {
        $mail = $this->mailFor(ipAddress: null);

        $this->assertSame('', $mail->content()->with['requestDetails']);
        $this->assertDoesNotMatchRegularExpression('/\+0530 ·/', $mail->render());
        $mail->assertDontSeeInText('+0530 ·');
    }

    // --- Nullable organization name ---

    public function test_a_missing_organization_name_falls_back_to_the_generic_wording(): void
    {
        $mail = $this->mailFor(organizationName: null);

        $this->assertStringContainsString('Pivot for Organizations staff account.', $mail->render());
        $this->assertStringNotContainsString('<strong style="font-weight:500; color:#161d15;"></strong>', $mail->render());
        $mail->assertSeeInText('reset the password for your Pivot for Organizations staff account.');
    }

    public function test_a_given_organization_name_is_used_in_both_versions(): void
    {
        $mail = $this->mailFor(organizationName: 'Acme Health');

        $this->assertStringContainsString('>Acme Health</strong> staff account.', $mail->render());
        $mail->assertSeeInText('reset the password for your Acme Health staff account.');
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

        $html = $this->mailFor()->render();

        $this->assertStringContainsString('>Help centre</a>', $html);
        $this->assertStringContainsString('>Privacy</a>', $html);
        $this->assertStringContainsString('>Terms</a>', $html);
    }

    // --- Plain-text email ---

    public function test_the_text_email_has_the_same_essentials(): void
    {
        $mail = $this->mailFor();

        $mail->assertSeeInText('Hi Sarah,');
        $mail->assertSeeInText('Your code: '.self::CODE);
        $mail->assertSeeInText('It expires in 10 minutes and can be used once.');
        $mail->assertSeeInText("Didn't request this?");
        $mail->assertSeeInText('Keep this code private.');
        $mail->assertSeeInText('Requested for sarah@acmehealth.com');
        $mail->assertSeeInText('Need help? help@pivot.test');
    }

    public function test_the_text_email_prints_apostrophes_and_ampersands_as_written(): void
    {
        $mail = $this->mailFor("O'Brien Sean", 'Smith & Co');

        $mail->assertSeeInText("Hi O'Brien,");
        $mail->assertSeeInText('reset the password for your Smith & Co staff account.');
        $mail->assertDontSeeInText('&#039;');
        $mail->assertDontSeeInText('&amp;');
    }

    public function test_the_html_email_still_escapes_those_values(): void
    {
        $html = $this->mailFor("O'Brien Sean", 'Smith & Co <b>Ltd</b>')->render();

        $this->assertStringContainsString('Hi O&#039;Brien,', $html);
        $this->assertStringContainsString('Smith &amp; Co &lt;b&gt;Ltd&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Ltd</b>', $html);
    }

    public function test_the_text_email_collapses_line_breaks_and_prints_markup_literally(): void
    {
        $mail = $this->mailFor("Sean\r\nBcc: x@evil.test", "Smith & Co\nFAKE LINE <b>bold</b>", ipAddress: "203.0.113.7\nINJECTED");

        $mail->assertSeeInText('Hi Sean Bcc:,');
        $mail->assertSeeInText('your Smith & Co FAKE LINE <b>bold</b> staff account.');
        $mail->assertSeeInText('203.0.113.7 INJECTED');
        $mail->assertDontSeeInText("\nBcc:");
        $mail->assertDontSeeInText("\r");
        $mail->assertDontSeeInText("\nFAKE LINE");
        $mail->assertDontSeeInText("\nINJECTED");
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

        Mail::assertSent(OrganizationDashboardResetCodeMail::class, fn ($mail) => $mail->hasTo('sarah@acmehealth.com'));
        Mail::assertNotQueued(OrganizationDashboardResetCodeMail::class);
    }

    // --- Logo ---

    public function test_the_reset_code_email_is_sent_with_the_logo_embedded_as_an_inline_image(): void
    {
        config(['organization.mail.logo_url' => null]);

        $this->mailFor()->to('sarah@acmehealth.com')->from('no-reply@pivot.test')->send(Mail::mailer('array'));

        $raw = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->toString();

        $this->assertSame(1, preg_match('/^Content-ID: <([^>]+)>/mi', $raw, $match));
        $this->assertStringContainsString('Content-Disposition: inline', $raw);
        $this->assertStringContainsString('Content-Type: image/', $raw);
        // The HTML part is quoted-printable; decode it so a soft line break cannot split the reference.
        $this->assertStringContainsString('src="cid:'.$match[1].'"', quoted_printable_decode($raw));
    }

    public function test_the_reset_code_email_uses_the_logo_url_instead_when_one_is_set(): void
    {
        config(['organization.mail.logo_url' => 'https://cdn.example.com/logo.png']);

        $this->mailFor()->to('sarah@acmehealth.com')->from('no-reply@pivot.test')->send(Mail::mailer('array'));

        $raw = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->toString();

        $this->assertStringNotContainsString('Content-ID:', $raw);
        $this->assertStringContainsString('src="https://cdn.example.com/logo.png"', quoted_printable_decode($raw));
    }
}
