<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class AppStoreConnectService
{
    /** Apple rejects tokens that live longer than 20 minutes. */
    private const TOKEN_LIFETIME_SECONDS = 15 * 60;

    /** Pauses before retrying after 429, 5xx or a network error. */
    private const RETRY_DELAYS_MS = [1000, 5000, 15000];

    /**
     * Create a signed token for the App Store Connect API.
     *
     * The token and the private key are secrets: never log or return them to a client.
     */
    public function token(): string
    {
        $keyId = $this->setting('key_id');
        $issuerId = $this->setting('issuer_id');
        $keyPath = $this->setting('key_path');

        if (! is_file($keyPath) || ! is_readable($keyPath)) {
            throw new RuntimeException('App Store Connect key file is missing or cannot be read.');
        }

        $issuedAt = now()->timestamp;

        try {
            return JWT::encode([
                'iss' => $issuerId,
                'iat' => $issuedAt,
                'exp' => $issuedAt + self::TOKEN_LIFETIME_SECONDS,
                'aud' => 'appstoreconnect-v1',
            ], file_get_contents($keyPath), 'ES256', $keyId);
        } catch (Throwable) {
            // The original exception is not chained, so key material cannot reach the logs through it.
            throw new RuntimeException('App Store Connect token could not be signed. Check the key file.');
        }
    }

    /**
     * Download the daily sales summary report for one date (Y-m-d, Pacific Time).
     *
     * Returns the tab separated report text, or null when Apple answers 404
     * (no sales that day, or the report is not ready yet).
     */
    public function dailySalesReport(string $date): ?string
    {
        $vendorNumber = $this->setting('vendor_number');

        try {
            $response = Http::baseUrl($this->setting('url'))
                ->withToken($this->token())
                ->accept('application/a-gzip, application/json')
                ->timeout(30)
                ->retry(self::RETRY_DELAYS_MS, 0, fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException
                        && ($e->response->status() === 429 || $e->response->serverError())), throw: false)
                ->get('/v1/salesReports', [
                    'filter[frequency]' => 'DAILY',
                    'filter[reportType]' => 'SALES',
                    'filter[reportSubType]' => 'SUMMARY',
                    'filter[version]' => '1_0',
                    'filter[vendorNumber]' => $vendorNumber,
                    'filter[reportDate]' => $date,
                ]);
        } catch (ConnectionException) {
            // Not chained: the original message contains the request URL with the vendor number.
            throw new RuntimeException("Could not connect to App Store Connect for {$date}.");
        }

        if ($response->notFound()) {
            return null;
        }

        if (! $response->successful()) {
            $detail = str_replace($vendorNumber, '[vendor]', (string) $response->json('errors.0.detail'));

            throw new RuntimeException(
                trim("App Store Connect returned HTTP {$response->status()} for {$date}. {$detail}"),
                $response->status()
            );
        }

        return $this->reportText($response->body(), $date);
    }

    /** Unzip only when the body is still compressed, then make sure it looks like a report. */
    private function reportText(string $body, string $date): string
    {
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = @gzdecode($body);

            if ($body === false) {
                throw new RuntimeException("The report for {$date} could not be unzipped.");
            }
        }

        if (! str_contains(explode("\n", $body, 2)[0], "\t")) {
            throw new RuntimeException("The response for {$date} is not a tab separated report.");
        }

        return $body;
    }

    private function setting(string $name): string
    {
        $value = (string) config("services.app_store_connect.{$name}");

        if ($value === '') {
            throw new RuntimeException("App Store Connect setting [{$name}] is not configured.");
        }

        return $value;
    }
}
