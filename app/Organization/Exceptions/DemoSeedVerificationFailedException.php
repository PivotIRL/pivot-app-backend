<?php

namespace App\Organization\Exceptions;

use RuntimeException;

/**
 * Thrown inside the demo seed transaction when the seeded data fails its consistency checks,
 * so the whole seed (and a --reseed cleanup before it) is rolled back.
 */
class DemoSeedVerificationFailedException extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The seeded demo data failed its consistency checks ('.count($problems).' problems). Nothing was written.');
    }
}
