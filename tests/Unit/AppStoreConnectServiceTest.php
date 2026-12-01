<?php

namespace Tests\Unit;

use App\Services\AppStoreConnectService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

/** Uses a throwaway key made for each test, and a fake Apple. No real credentials, network or database. */
class AppStoreConnectServiceTest extends TestCase
{
    private string $keyPath;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];

        // PHP on Windows needs to be told where its OpenSSL config file is.
        $opensslConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (is_file($opensslConfig)) {
            $options['config'] = $opensslConfig;
        }

        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key, 'Could not create a temporary test key.');
        $this->assertTrue(openssl_pkey_export($key, $privateKey, null, $options));
        $this->publicKey = openssl_pkey_get_details($key)['key'];

        $this->keyPath = tempnam(sys_get_temp_dir(), 'asc');
        file_put_contents($this->keyPath, $privateKey);

        config([
            'services.app_store_connect.key_id' => 'TESTKEY123',
            'services.app_store_connect.issuer_id' => '00000000-0000-0000-0000-000000000000',
            'services.app_store_connect.key_path' => $this->keyPath,
            'services.app_store_connect.url' => 'https://apple.test',
            'services.app_store_connect.vendor_number' => '99999999',
        ]);

        Http::preventStrayRequests();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        @unlink($this->keyPath);

        parent::tearDown();
    }

    public function test_token_is_signed_with_es256_and_has_the_claims_apple_expects(): void
    {
        $before = time();
        $token = (new AppStoreConnectService)->token();

        // decode() throws if the signature does not match the public key.
        $headers = new \stdClass;
        $claims = JWT::decode($token, new Key($this->publicKey, 'ES256'), $headers);

        $this->assertSame('ES256', $headers->alg);
        $this->assertSame('JWT', $headers->typ);
        $this->assertSame('TESTKEY123', $headers->kid);
        $this->assertSame('00000000-0000-0000-0000-000000000000', $claims->iss);
        $this->assertSame('appstoreconnect-v1', $claims->aud);
        $this->assertGreaterThanOrEqual($before, $claims->iat);
        $this->assertSame(900, $claims->exp - $claims->iat);
    }

    public function test_each_missing_setting_is_reported_by_name(): void
    {
        foreach (['key_id', 'issuer_id', 'key_path'] as $name) {
            $original = config("services.app_store_connect.{$name}");
            config(["services.app_store_connect.{$name}" => null]);

            try {
                (new AppStoreConnectService)->token();
                $this->fail("A token was created without {$name}.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString("[{$name}]", $exception->getMessage());
            }

            config(["services.app_store_connect.{$name}" => $original]);
        }
    }

    public function test_missing_key_file_is_rejected(): void
    {
        config(['services.app_store_connect.key_path' => $this->keyPath.'-missing']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('key file is missing');

        (new AppStoreConnectService)->token();
    }

    public function test_invalid_key_error_does_not_reveal_the_file_contents(): void
    {
        file_put_contents($this->keyPath, 'not-a-key-SECRET-CONTENT');

        try {
            (new AppStoreConnectService)->token();
            $this->fail('A token was created from an invalid key.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('could not be signed', $exception->getMessage());
            $this->assertStringNotContainsString('SECRET-CONTENT', (string) $exception);
            $this->assertNull($exception->getPrevious());
        }
    }

    private const REPORT = "Provider\tUnits\nAPPLE\t1\n";

    public function test_report_request_is_correct_and_gzip_is_unzipped(): void
    {
        Http::fake(['*' => Http::response(gzencode(self::REPORT))]);

        $this->assertSame(self::REPORT, (new AppStoreConnectService)->dailySalesReport('2026-11-01'));

        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://apple.test/v1/salesReports?')
                && $request->hasHeader('Authorization')
                && $query['filter'] === [
                    'frequency' => 'DAILY', 'reportType' => 'SALES', 'reportSubType' => 'SUMMARY',
                    'version' => '1_0', 'vendorNumber' => '99999999', 'reportDate' => '2026-11-01',
                ];
        });
    }

    public function test_already_unzipped_report_is_accepted(): void
    {
        Http::fake(['*' => Http::response(self::REPORT)]);

        $this->assertSame(self::REPORT, (new AppStoreConnectService)->dailySalesReport('2026-11-01'));
    }

    public function test_missing_report_returns_null_without_retrying(): void
    {
        Http::fake(['*' => Http::response(['errors' => []], 404)]);

        $this->assertNull((new AppStoreConnectService)->dailySalesReport('2026-11-01'));
        Http::assertSentCount(1);
    }

    public function test_permission_error_is_not_retried_and_hides_the_vendor_number(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['detail' => 'No access for 99999999']]], 403)]);

        try {
            (new AppStoreConnectService)->dailySalesReport('2026-11-01');
            $this->fail('A 403 was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame(403, $exception->getCode());
            $this->assertStringContainsString('No access', $exception->getMessage());
            $this->assertStringNotContainsString('99999999', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_rate_limit_and_server_errors_are_retried(): void
    {
        Http::fakeSequence()->push('', 429)->push('', 503)->push(gzencode(self::REPORT));

        $this->assertSame(self::REPORT, (new AppStoreConnectService)->dailySalesReport('2026-11-01'));
        Http::assertSentCount(3);
    }

    public function test_it_gives_up_after_repeated_server_errors(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(500);

        (new AppStoreConnectService)->dailySalesReport('2026-11-01');
    }

    public function test_network_error_does_not_reveal_the_request_url(): void
    {
        Http::fake(fn () => throw new ConnectionException('failed https://apple.test?vendor=99999999'));

        try {
            (new AppStoreConnectService)->dailySalesReport('2026-11-01');
            $this->fail('A network error was ignored.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('99999999', (string) $exception);
        }
    }

    public function test_unreadable_responses_are_rejected(): void
    {
        foreach (['<html>maintenance</html>', "\x1f\x8bbroken", ''] as $body) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response($body)]);

            try {
                (new AppStoreConnectService)->dailySalesReport('2026-11-01');
                $this->fail('An unreadable response was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('2026-11-01', $exception->getMessage());
            }
        }
    }
}
