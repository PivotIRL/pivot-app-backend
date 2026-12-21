<?php

namespace App\Organization\Support;

/**
 * Safety checks shared by organization:reports:seed-demo and organization:reports:cleanup-demo.
 *
 * Reading a plan needs none of these. Writing needs all of them:
 *  - the server opts in with ORGANIZATION_DEMO_SEED_ENABLED;
 *  - the exact "host:port/database" it is connected to is listed in ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS.
 *    There is no wildcard and no default, so a server that was never given the Staging target (Production
 *    included, even with a copied .env that lacks it) cannot write. --staging-confirmed does not replace this;
 *  - the operator types the database name;
 *  - when APP_ENV is "production" (a Staging server may use it), --staging-confirmed is also required.
 */
final class DemoSeedGuard
{
    /**
     * Where the command is about to write. Never includes credentials.
     *
     * @return array{environment: string, driver: string, host: string, port: string, database: string, target: string}
     */
    public static function target(): array
    {
        $config = self::connection();
        $host = (string) ($config['host'] ?? '');
        $port = (string) ($config['port'] ?? '') !== '' ? (string) $config['port'] : '5432';
        $database = (string) ($config['database'] ?? '');

        return [
            'environment' => (string) app()->environment(),
            'driver' => (string) ($config['driver'] ?? ''),
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'target' => strtolower("{$host}:{$port}/{$database}"),
        ];
    }

    /**
     * @return list<string> every reason writing is refused; empty means it may proceed
     */
    public static function refusals(?string $confirmedDatabase, bool $stagingConfirmed): array
    {
        $target = self::target();
        $config = self::connection();
        $reasons = [];

        if ($target['driver'] !== 'pgsql') {
            $reasons[] = "The database driver is \"{$target['driver']}\"; the demo data checks need PostgreSQL.";
        }

        // A URL or read/write hosts can point the connection somewhere other than the host and database shown.
        if (! empty($config['url']) || ! empty($config['read']) || ! empty($config['write'])) {
            $reasons[] = 'The connection uses a URL or separate read/write hosts, so its target cannot be verified.';
        }

        if (! (bool) config('organization.demo_reports.enabled')) {
            $reasons[] = 'ORGANIZATION_DEMO_SEED_ENABLED is not true on this server. Set it for the run only, then remove it.';
        }

        $allowed = (array) config('organization.demo_reports.allowed_targets', []);
        if ($allowed === []) {
            $reasons[] = 'ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS is empty on this server. Set it to the Staging target, host:port/database.';
        } elseif (! in_array($target['target'], $allowed, true)) {
            $reasons[] = "This database ({$target['target']}) is not in ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS.";
        }

        if ($confirmedDatabase === null || $confirmedDatabase === '' || $confirmedDatabase !== $target['database']) {
            $reasons[] = 'Pass --confirm-database=<the database name shown above> to confirm the target.';
        }

        if (app()->environment('production') && ! $stagingConfirmed) {
            $reasons[] = 'APP_ENV is "production". If this really is the Staging server, pass --staging-confirmed.';
        }

        return $reasons;
    }

    /** @return array<string, mixed> */
    private static function connection(): array
    {
        return (array) config('database.connections.'.config('database.default'));
    }
}
