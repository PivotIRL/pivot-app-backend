<?php

namespace App\Organization\Data;

use Closure;
use LogicException;
use SensitiveParameter;

/**
 * A freshly issued password reset code. The plain code is only ever read through reveal(), at the moment
 * the email is built.
 *
 * It is held in a closure, not a property, so var_export(), (array), json_encode() and print_r() show
 * nothing. It cannot be turned into a string, serialized or unserialized, and the constructor parameter
 * is redacted from stack traces.
 */
final class IssuedResetCode
{
    private Closure $reveal;

    public function __construct(
        private int $id,
        private string $hash,
        #[SensitiveParameter] string $plain,
    ) {
        $this->reveal = static fn (): string => $plain;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function hash(): string
    {
        return $this->hash;
    }

    public function reveal(): string
    {
        return ($this->reveal)();
    }

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'plain' => '[REDACTED]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('A reset code must not be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('A reset code must not be unserialized.');
    }
}
