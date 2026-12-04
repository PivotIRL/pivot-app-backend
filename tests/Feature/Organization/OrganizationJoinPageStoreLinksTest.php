<?php

namespace Tests\Feature\Organization;

use Tests\Feature\Organization\Concerns\PreventsDatabaseAccess;
use Tests\TestCase;

/**
 * The store links on the invitation join page (GET /organization/join).
 *
 * The page view is rendered directly with the values OrganizationJoinPageController passes it
 * (config organization.invitation.ios_store_url and android_store_url), so no database is needed.
 * Controller-level behaviour for real invitations is covered by OrganizationInvitationLinkTest.
 */
class OrganizationJoinPageStoreLinksTest extends TestCase
{
    use PreventsDatabaseAccess;

    private const APP_STORE = 'https://apps.apple.com/app/6760004980';

    private const PLAY_STORE = 'https://play.google.com/store/apps/details?id=com.pivotirl.mobile';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventDatabaseAccess();
    }

    private function page(?string $iosStoreUrl, ?string $androidStoreUrl, string $state = 'valid'): string
    {
        return view('organization.member-invitation', [
            'state' => $state,
            'organizationName' => 'Acme Health',
            'code' => 'ABC234',
            'appLink' => null,
            'iosStoreUrl' => $iosStoreUrl,
            'androidStoreUrl' => $androidStoreUrl,
        ])->render();
    }

    public function test_the_page_keys_are_the_same_values_as_the_email_store_urls(): void
    {
        $this->assertSame(config('organization.mail.app_store_url'), config('organization.invitation.ios_store_url'));
        $this->assertSame(config('organization.mail.play_store_url'), config('organization.invitation.android_store_url'));
    }

    public function test_both_store_links_are_shown_on_a_valid_invitation(): void
    {
        $html = $this->page(self::APP_STORE, self::PLAY_STORE);

        $this->assertStringContainsString('<a href="'.self::APP_STORE.'">App Store</a>', $html);
        $this->assertStringContainsString('<a href="https://play.google.com/store/apps/details?id=com.pivotirl.mobile">Google Play</a>', $html);
        $this->assertStringContainsString('have the app?', $html);
    }

    /**
     * With a null store URL the page currently prints <a href="">, a link that reloads the page.
     * These two tests describe the safe behaviour. They fail until the view (or controller) hides a
     * link whose URL is missing. See the report: this needs an approved production fix.
     */
    public function test_a_missing_app_store_url_does_not_leave_an_empty_link(): void
    {
        $html = $this->page(null, self::PLAY_STORE);

        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringNotContainsString('>App Store</a>', $html);
        $this->assertStringContainsString('>Google Play</a>', $html);
    }

    public function test_missing_store_urls_do_not_leave_empty_links_or_a_dangling_heading(): void
    {
        $html = $this->page(null, null);

        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringNotContainsString('>App Store</a>', $html);
        $this->assertStringNotContainsString('>Google Play</a>', $html);
        $this->assertStringNotContainsString('have the app?', $html);
        $this->assertStringContainsString('ABC234', $html);
    }

    public function test_the_other_states_never_show_store_links(): void
    {
        foreach (['joined', 'expired', 'invalid'] as $state) {
            $html = $this->page(self::APP_STORE, self::PLAY_STORE, $state);

            $this->assertStringNotContainsString('>App Store</a>', $html, $state);
            $this->assertStringNotContainsString('>Google Play</a>', $html, $state);
        }
    }
}
