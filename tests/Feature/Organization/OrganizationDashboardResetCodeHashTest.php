<?php

namespace Tests\Feature\Organization;

use App\Organization\Models\OrganizationDashboardResetCode;
use Tests\Feature\Organization\Concerns\PreventsDatabaseAccess;
use Tests\TestCase;

/**
 * How the reset code is hashed. Needs the application for the app key, but no database.
 * The code below is a made-up sample.
 */
class OrganizationDashboardResetCodeHashTest extends TestCase
{
    use PreventsDatabaseAccess;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventDatabaseAccess();
    }

    public function test_the_hash_is_64_hex_characters_and_never_contains_the_code(): void
    {
        $hash = OrganizationDashboardResetCode::hashFor(5, '482916');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertStringNotContainsString('482916', $hash);
    }

    public function test_the_same_account_and_code_always_give_the_same_hash(): void
    {
        $this->assertSame(
            OrganizationDashboardResetCode::hashFor(5, '482916'),
            OrganizationDashboardResetCode::hashFor(5, '482916'),
        );
    }

    public function test_the_hash_depends_on_the_code_and_the_account(): void
    {
        $base = OrganizationDashboardResetCode::hashFor(5, '482916');

        $this->assertNotSame($base, OrganizationDashboardResetCode::hashFor(5, '482917'));
        $this->assertNotSame($base, OrganizationDashboardResetCode::hashFor(6, '482916'));
        $this->assertNotSame($base, OrganizationDashboardResetCode::hashFor(5, '048291'));
    }

    public function test_the_hash_is_keyed_with_the_app_key_and_is_not_a_plain_sha256(): void
    {
        $hash = OrganizationDashboardResetCode::hashFor(5, '482916');

        $this->assertNotSame(hash('sha256', '5|482916'), $hash);
        $this->assertSame(hash_hmac('sha256', '5|482916', (string) config('app.key')), $hash);

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

        $this->assertNotSame($hash, OrganizationDashboardResetCode::hashFor(5, '482916'));
    }
}
