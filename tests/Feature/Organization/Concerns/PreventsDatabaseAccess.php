<?php

namespace Tests\Feature\Organization\Concerns;

/**
 * For tests that only render views and Mailables. phpunit.xml points the default connection at a
 * real PostgreSQL database, so this swaps in an empty in-memory SQLite one. A test that touches
 * the database by mistake then fails instead of reaching a real database.
 */
trait PreventsDatabaseAccess
{
    protected function preventDatabaseAccess(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
    }
}
