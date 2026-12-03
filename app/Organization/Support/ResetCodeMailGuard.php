<?php

namespace App\Organization\Support;

/**
 * Decides whether password reset CODES may be sent with the configured mailer.
 *
 * The log mailer writes the whole email, code included, to storage/logs, and the array mailer drops it.
 * - In production and staging they are always refused, even if the opt-in is on.
 * - Everywhere else they are refused unless ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER is
 *   explicitly enabled, which is meant for a developer machine only. It defaults to off.
 * The same rules apply inside a failover or roundrobin chain, so a chain that ends in log is refused too.
 *
 * It guards reset codes and first-time dashboard sign-in details (which contain a plain password).
 * Setup and reset-link emails keep their current behaviour.
 */
final class ResetCodeMailGuard
{
    // The opt-in can never switch the log or array mailers on in these environments.
    private const PROTECTED_ENVIRONMENTS = ['production', 'staging'];

    private const UNSAFE_TRANSPORTS = ['log', 'array'];

    private const CHAIN_TRANSPORTS = ['failover', 'roundrobin'];

    /**
     * @param  array<string, array<string, mixed>>  $mailers  config('mail.mailers')
     */
    public function __construct(
        private readonly string $environment,
        private readonly bool $allowLogOrArrayMailers,
        private readonly ?string $defaultMailer,
        private readonly array $mailers,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) app()->environment(),
            (bool) config('organization.dashboard.reset_code_allow_log_mailer', false),
            config('mail.default'),
            (array) config('mail.mailers', []),
        );
    }

    public function allows(): bool
    {
        return $this->isSafe($this->defaultMailer, []);
    }

    private function logOrArrayMailersAreAllowed(): bool
    {
        if (in_array(strtolower(trim($this->environment)), self::PROTECTED_ENVIRONMENTS, true)) {
            return false;
        }

        return $this->allowLogOrArrayMailers;
    }

    /**
     * @param  list<string>  $visiting
     */
    private function isSafe(?string $name, array $visiting): bool
    {
        // An unknown or missing mailer, or a chain that loops back on itself, cannot be shown to be safe.
        if ($name === null || ! isset($this->mailers[$name]) || in_array($name, $visiting, true)) {
            return false;
        }

        $config = $this->mailers[$name];
        $transport = $config['transport'] ?? null;

        if (! is_string($transport)) {
            return false;
        }

        if (in_array($transport, self::UNSAFE_TRANSPORTS, true)) {
            return $this->logOrArrayMailersAreAllowed();
        }

        if (in_array($transport, self::CHAIN_TRANSPORTS, true)) {
            $members = $config['mailers'] ?? [];

            if (! is_array($members) || $members === []) {
                return false;
            }

            foreach ($members as $member) {
                if (! $this->isSafe(is_string($member) ? $member : null, [...$visiting, $name])) {
                    return false;
                }
            }
        }

        return true;
    }
}
