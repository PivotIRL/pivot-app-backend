<?php

namespace Tests\Feature\Organization;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\Feature\Organization\Concerns\PreventsDatabaseAccess;
use Tests\TestCase;

/**
 * The shared email layout and the credentials box. No database is used.
 */
class OrganizationMailComponentsTest extends TestCase
{
    use PreventsDatabaseAccess;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventDatabaseAccess();

        config([
            'organization.mail.support_email' => 'help@pivot.test',
            'organization.mail.help_url' => null,
            'organization.mail.privacy_url' => null,
            'organization.mail.terms_url' => null,
            'organization.mail.logo_url' => 'https://dashboard.pivot.test/logo.png',
            'organization.mail.font_url' => 'https://fonts.test/bricolage.css',
        ]);
    }

    private function layout(string $slot = 'BODY', string $title = 'A title', string $preheader = 'A preview', ?Message $message = null): string
    {
        return Blade::render(
            '<x-organization-mail :title="$title" :preheader="$preheader" :message="$message">{!! $slot !!}</x-organization-mail>',
            compact('title', 'preheader', 'slot', 'message'),
        );
    }

    /**
     * @return array{0: string, 1: Email}
     */
    private function layoutWithMessage(): array
    {
        $email = new Email;

        return [$this->layout(message: new Message($email)), $email];
    }

    public function test_the_layout_wraps_the_content_with_the_title_preview_logo_and_card(): void
    {
        $html = $this->layout('<p>Hello there</p>');

        $this->assertStringContainsString('<title>A title</title>', $html);
        $this->assertStringContainsString('A preview', $html);
        $this->assertStringContainsString('<p>Hello there</p>', $html);
        $this->assertStringContainsString('src="https://dashboard.pivot.test/logo.png"', $html);
        $this->assertStringContainsString('Pivot for Organizations', $html);
        $this->assertStringContainsString('max-width:560px', $html);
    }

    public function test_the_layout_escapes_the_title_and_preview(): void
    {
        $html = $this->layout('BODY', '<script>alert(1)</script>', '<b>preview</b>');

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<b>preview</b>', $html);
    }

    public function test_the_footer_shows_the_support_email_from_config(): void
    {
        $html = $this->layout();

        $this->assertStringContainsString('href="mailto:help@pivot.test"', $html);
        $this->assertStringContainsString('Need help?', $html);

        config(['organization.mail.support_email' => 'other@pivot.test']);

        $this->assertStringContainsString('href="mailto:other@pivot.test"', $this->layout());
    }

    public function test_footer_links_without_a_url_are_hidden(): void
    {
        $html = $this->layout();

        $this->assertStringNotContainsString('Help centre', $html);
        $this->assertStringNotContainsString('Privacy', $html);
        $this->assertStringNotContainsString('Terms', $html);
    }

    public function test_each_footer_link_shows_only_when_its_url_is_set(): void
    {
        config(['organization.mail.privacy_url' => 'https://pivot.test/privacy']);
        $html = $this->layout();

        $this->assertStringContainsString('href="https://pivot.test/privacy"', $html);
        $this->assertStringContainsString('>Privacy</a>', $html);
        $this->assertStringNotContainsString('Help centre', $html);
        $this->assertStringNotContainsString('>Terms</a>', $html);

        config([
            'organization.mail.help_url' => 'https://pivot.test/help',
            'organization.mail.terms_url' => 'https://pivot.test/terms',
        ]);
        $html = $this->layout();

        $this->assertStringContainsString('>Help centre</a>', $html);
        $this->assertStringContainsString('href="https://pivot.test/help"', $html);
        $this->assertStringContainsString('>Terms</a>', $html);
        $this->assertStringContainsString('href="https://pivot.test/terms"', $html);
    }

    public function test_the_font_link_is_included_only_when_configured(): void
    {
        $this->assertStringContainsString('<link href="https://fonts.test/bricolage.css" rel="stylesheet">', $this->layout());

        config(['organization.mail.font_url' => null]);

        $this->assertStringNotContainsString('<link href=', $this->layout());
    }

    public static function unusableLogoUrls(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'relative path' => ['/logo.png'],
            'http' => ['http://cdn.example.com/logo.png'],
            'javascript' => ['javascript:alert(1)'],
            'malformed' => ['https://'],
        ];
    }

    #[DataProvider('unusableLogoUrls')]
    public function test_without_a_message_the_logo_is_left_out_when_the_url_is_missing_or_unsuitable(?string $logoUrl): void
    {
        config(['organization.mail.logo_url' => $logoUrl]);

        $html = $this->layout();

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('src=""', $html);
        $this->assertStringNotContainsString('padding-right:10px', $html);
        $this->assertStringContainsString('Pivot for Organizations', $html);
        $this->assertStringContainsString('BODY', $html);
        $this->assertStringContainsString('Need help?', $html);
    }

    public function test_the_logo_is_shown_for_a_valid_https_url(): void
    {
        config(['organization.mail.logo_url' => 'https://cdn.example.com/logo.png']);

        $html = $this->layout();

        $this->assertStringContainsString('<img src="https://cdn.example.com/logo.png"', $html);
        $this->assertStringContainsString('alt="Pivot"', $html);
    }

    public function test_the_logo_url_is_escaped(): void
    {
        config(['organization.mail.logo_url' => 'https://cdn.example.com/logo.png?a=1&b=2']);

        $html = $this->layout();

        $this->assertStringContainsString('src="https://cdn.example.com/logo.png?a=1&amp;b=2"', $html);
        $this->assertStringNotContainsString('a=1&b=2', $html);
    }

    // --- Embedded logo (public/assets/img/logo.png) ---

    #[DataProvider('unusableLogoUrls')]
    public function test_with_a_message_and_no_usable_url_the_logo_file_is_embedded(?string $logoUrl): void
    {
        config(['organization.mail.logo_url' => $logoUrl]);

        [$html, $email] = $this->layoutWithMessage();

        $this->assertMatchesRegularExpression('/<img src="cid:[^"]+" width="32" height="32" alt="Pivot"/', $html);

        $attachments = $email->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('image', $attachments[0]->getMediaType());
        $this->assertSame(file_get_contents(public_path('assets/img/logo.png')), $attachments[0]->getBody());
        $this->assertStringContainsString('Content-Disposition: inline', $attachments[0]->toString());
    }

    public function test_with_a_message_a_valid_https_url_wins_and_nothing_is_embedded(): void
    {
        config(['organization.mail.logo_url' => 'https://cdn.example.com/logo.png']);

        [$html, $email] = $this->layoutWithMessage();

        $this->assertStringContainsString('<img src="https://cdn.example.com/logo.png"', $html);
        $this->assertStringNotContainsString('cid:', $html);
        $this->assertSame([], $email->getAttachments());
    }

    public function test_the_logo_file_is_embedded_once_per_render(): void
    {
        config(['organization.mail.logo_url' => null]);

        [$html, $email] = $this->layoutWithMessage();

        $this->assertSame(1, substr_count($html, 'cid:'));
        $this->assertCount(1, $email->getAttachments());
    }

    public function test_the_credentials_box_shows_the_email_password_and_note(): void
    {
        $html = Blade::render(
            '<x-organization-mail-credentials :email="$email" :password="$password">Change it later</x-organization-mail-credentials>',
            ['email' => 'sarah@acmehealth.com', 'password' => 'Kx7mP2vNq9wR4t'],
        );

        $this->assertStringContainsString('>Email</p>', $html);
        $this->assertStringContainsString('sarah@acmehealth.com', $html);
        $this->assertStringContainsString('>Password</p>', $html);
        $this->assertStringContainsString('Kx7mP2vNq9wR4t', $html);
        $this->assertStringContainsString('Change it later', $html);
    }

    public function test_the_credentials_box_escapes_its_values(): void
    {
        $html = Blade::render(
            '<x-organization-mail-credentials :email="$email" :password="$password">Note</x-organization-mail-credentials>',
            ['email' => '<i>a@b.test</i>', 'password' => '<script>x</script>'],
        );

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<i>a@b.test</i>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }
}
