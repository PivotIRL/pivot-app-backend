<?php

namespace App\Organization\Mail;

use App\Models\User;
use App\Organization\Enums\OrganizationRole;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\Factory as Queue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * Sign-in details for someone added to an organization. The role decides the email:
 * ORG_MEMBER gets the Pivot app email, every other role gets the Organization Dashboard email.
 *
 * The plain password only exists in this message. It is never queued, because a queued message
 * stores its data, including the password, in the jobs table.
 */
class OrganizationSignInDetailsMail extends Mailable
{
    public string $firstName;

    public bool $isDashboard;

    public string $roleLabel;

    public ?string $signInUrl = null;

    /**
     * @param  string  $email  The address the person signs in with (the app user's or the dashboard account's email).
     * @param  string  $password  The plain password, already saved as a hash by the caller.
     */
    public function __construct(
        public User $user,
        public string $email,
        #[SensitiveParameter] public string $password,
        public string $organizationName,
        public OrganizationRole $role,
        public CarbonInterface $sentAt,
    ) {
        $this->firstName = Str::before(trim($user->name), ' ');
        $this->isDashboard = $role->isAdministrative();
        $this->roleLabel = $role->label();

        if ($this->isDashboard) {
            $dashboardUrl = config('organization.dashboard.url');

            if (! $dashboardUrl) {
                throw new RuntimeException('ORGANIZATION_DASHBOARD_URL is not configured.');
            }

            $this->signInUrl = rtrim($dashboardUrl, '/').'/login';
        }
    }

    // The subject never contains the password: subjects show on lock screens and notification previews.
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->isDashboard
                ? 'Your Pivot for Organizations dashboard sign-in details'
                : 'Welcome to Pivot: your sign-in details',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: $this->isDashboard
                ? 'emails.organization-sign-in-details-dashboard'
                : 'emails.organization-sign-in-details-app',
            text: 'emails.organization-sign-in-details-text',
            with: [
                'sentAtText' => $this->sentAt->copy()->setTimezone(config('organization.mail.timezone'))->format('j M Y, H:i T'),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }

    public function queue(Queue $queue): never
    {
        throw new LogicException('Sign-in details contain a plain password and must not be queued.');
    }

    public function later($delay, Queue $queue): never
    {
        throw new LogicException('Sign-in details contain a plain password and must not be queued.');
    }
}
