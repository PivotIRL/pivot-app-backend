<?php

namespace App\Organization\Mail;

use App\Organization\Models\OrganizationDashboardAccount;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Factory as Queue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * Password reset code for an Organization Dashboard account.
 *
 * The plain code only exists in this message. It is never queued, because a queued message
 * stores its data, including the code, in the jobs table.
 */
class OrganizationDashboardResetCodeMail extends Mailable
{
    public string $firstName;

    public int $expiresInMinutes;

    /**
     * @param  string  $code  The plain code; the caller stores only its hash.
     * @param  CarbonInterface  $requestedAt  Taken when the request arrives, before any deferred work.
     * @param  string|null  $ipAddress  Read before deferred work, because the request is gone by then.
     */
    public function __construct(
        public OrganizationDashboardAccount $account,
        #[SensitiveParameter] public string $code,
        public ?string $organizationName,
        public CarbonInterface $requestedAt,
        public ?string $ipAddress = null,
        public ?string $device = null,
        public ?string $location = null,
    ) {
        $this->firstName = Str::before(trim($account->user->name), ' ');
        $this->expiresInMinutes = (int) config('organization.dashboard.reset_code_ttl_minutes');
    }

    // The subject never contains the code: subjects show on lock screens and notification previews.
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Pivot for Organizations password reset code',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.organization-dashboard-reset-code',
            text: 'emails.organization-dashboard-reset-code-text',
            with: [
                'requestedAtText' => $this->requestedAt->copy()->setTimezone(config('organization.mail.timezone'))->format('j M Y, H:i T'),
                'requestDetails' => collect([$this->device, $this->location, $this->ipAddress])->filter()->implode(' · '),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }

    public function queue(Queue $queue): never
    {
        throw new LogicException('A reset code must not be queued.');
    }

    public function later($delay, Queue $queue): never
    {
        throw new LogicException('A reset code must not be queued.');
    }
}
