<?php

namespace Tests\Feature\Organization\Support;

use RuntimeException;

/**
 * The only database the reset-code concurrency test may run against: the isolated scratch PostgreSQL server.
 *
 * Everything must match exactly. There are no patterns, no "close enough" names, and no other hosts or ports.
 * It works on plain configuration arrays and never opens a database connection.
 */
final class ScratchDatabaseWhitelist
{
    public const DRIVER = 'pgsql';

    public const HOST = '127.0.0.1';

    public const PORT = '55432';

    public const DATABASE = 'pivot_scratch';

    /**
     * @param  array<string, mixed>  $config  The effective connection configuration, for example config('database.connections.pgsql').
     * @return list<string> Every reason the configuration is refused. Empty means it is the scratch database.
     */
    public static function violations(array $config): array
    {
        $reasons = [];

        if (($config['driver'] ?? null) !== self::DRIVER) {
            $reasons[] = 'the driver is '.self::describe($config['driver'] ?? null).', not "'.self::DRIVER.'"';
        }

        if (($config['host'] ?? null) !== self::HOST) {
            $reasons[] = 'the host is '.self::describe($config['host'] ?? null).', not "'.self::HOST.'"';
        }

        if (! self::portMatches($config['port'] ?? null)) {
            $reasons[] = 'the port is '.self::describe($config['port'] ?? null).', not "'.self::PORT.'"';
        }

        if (($config['database'] ?? null) !== self::DATABASE) {
            $reasons[] = 'the database is '.self::describe($config['database'] ?? null).', not "'.self::DATABASE.'"';
        }

        // A URL can silently replace the host, port and database above, and read/write blocks can send
        // queries to other servers, so neither may be present.
        if (! empty($config['url'])) {
            $reasons[] = 'a connection URL is set, which can override the host, port and database';
        }

        foreach (['read', 'write'] as $key) {
            if (! empty($config[$key])) {
                $reasons[] = "a \"{$key}\" connection block is set, which can use other servers";
            }
        }

        return $reasons;
    }

    public static function isAllowed(array $config): bool
    {
        return self::violations($config) === [];
    }

    /**
     * @throws RuntimeException
     */
    public static function assertAllowed(array $config): void
    {
        $reasons = self::violations($config);

        if ($reasons !== []) {
            throw new RuntimeException(
                'Only '.self::DRIVER.' on '.self::HOST.':'.self::PORT.' with the database "'.self::DATABASE.'" is allowed, but '
                .implode('; ', $reasons).'.'
            );
        }
    }

    // The port may be an integer or a string, but it must be exactly 55432: no spaces, no leading zeros.
    private static function portMatches(mixed $port): bool
    {
        return (is_int($port) || is_string($port)) && (string) $port === self::PORT;
    }

    // Only the value itself is shown, never a password or anything else from the configuration.
    private static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'missing',
            is_string($value) => $value === '' ? 'blank' : '"'.$value.'"',
            is_scalar($value) => '"'.var_export($value, true).'"',
            default => 'not a simple value',
        };
    }
}
