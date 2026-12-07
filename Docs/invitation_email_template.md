# Organization · Sign-in Details Emails (Pivot app and Dashboard)

**Goal:** When someone is added to an organization, email them the email and password they sign in with. The role decides which email they get:

- **`ORG_MEMBER`** gets the **app email**. They sign in to the Pivot mobile app, and the email links to the App Store and Google Play in case they don't have the app yet.
- **Every other role** (`ORG_OWNER`, `ORG_ADMIN`, `ORG_ANALYST`) gets the **dashboard email**. They sign in to the Organization Dashboard to manage the organization.

Both emails say the password can be changed later. This document holds the Blade templates, the values the backend passes in, the settings in `.env`, and how the password is created and sent.

**Status:** the **dashboard email is implemented and sent** (section 10). The **app email is built but not sent**: Pivot never creates app accounts for organizations. Members join with the Pivot app account they already have (invitation, work email or code), so there is no new app password to send, and sending one would replace the password they use today.

Both use the same look as the reset code email in [forget_password_email_template.md](forget_password_email_template.md): same card, colors, header, footer and brand font, Bricolage Grotesque, for every line including the password.

---

## 1. Which email each role gets

The rule already exists in the code: `OrganizationRole::isAdministrative()` is `false` only for `ORG_MEMBER`.

| Role | `isAdministrative()` | Email | Password it sets | Signs in to |
|---|---|---|---|---|
| `ORG_MEMBER` | `false` | App email (built, **not sent**) | None: members keep their existing `users.password` | Pivot mobile app |
| `ORG_ANALYST` | `true` | Dashboard email | `organization_dashboard_accounts.password` | Organization Dashboard |
| `ORG_ADMIN` | `true` | Dashboard email | `organization_dashboard_accounts.password` | Organization Dashboard |
| `ORG_OWNER` | `true` | Dashboard email | `organization_dashboard_accounts.password` | Organization Dashboard |

The app password and the dashboard password are separate. Setting one never changes the other, and the dashboard email says so.

### When to send

| Email | Sent when | Never sent when |
|---|---|---|
| App email | Not sent (see Status above) | Always: members keep the app password they already have |
| Dashboard email | An `ORG_OWNER`, `ORG_ADMIN` or `ORG_ANALYST` role is assigned, or an invitation for one is accepted, and the person's dashboard account has no password yet and is not disabled | The account already has a password, or is disabled. Pivot staff roles and the provisioning command send the setup link instead |

The provisioning service checks these rules (section 10).

---

## 2. Files

| Action | File |
|---|---|
| Add | `resources/views/components/organization-mail.blade.php` (shared layout: head, card, logo, footer) |
| Add | `resources/views/components/organization-mail-credentials.blade.php` (the grey email and password box) |
| Add | `app/Organization/Mail/OrganizationSignInDetailsMail.php` |
| Add | `resources/views/emails/organization-sign-in-details-app.blade.php` |
| Add | `resources/views/emails/organization-sign-in-details-dashboard.blade.php` |
| Add | `resources/views/emails/organization-sign-in-details-text.blade.php` (plain text for both) |
| Add | `app/Organization/Services/OrganizationSignInDetailsService.php` |
| Change | `app/Organization/Services/OrganizationDashboardProvisioningService.php`: `provision()` takes the organization, role and actor, and sends the sign-in details when it has them |
| Change | `app/Organization/Services/RoleAssignmentService.php` and `CorporateOnboardingService.php`: pass the organization, role and actor to `provision()` |
| Change | `app/Organization/Repositories/Contracts/OrganizationDashboardAccountRepositoryInterface.php` and `OrganizationDashboardAccountRepository.php`: add `findForUpdate()` and `clearPasswordIfUnchanged()` |
| Change | `app/Organization/Enums/AuditAction.php`: add `SIGN_IN_DETAILS_SENT` (`organization_dashboard.sign_in_details_sent`) |
| Change | `config/organization.php`: the `mail` section from the reset code document, plus the two store links |
| Change | `.env.example`, `.env`, staging and production env: add the store link keys |
| Change | `resources/views/invite-fallback.blade.php`: read the store links from config instead of hard-coding them |
| Add | `tests/Feature/Organization/OrganizationSignInDetailsMailTest.php` and `tests/Feature/Organization/OrganizationSignInDetailsServiceTest.php` |

No migration is needed. Both passwords are already stored as hashes through the `hashed` cast.

The reset code email uses the same shared layout component.

---

## 3. Dynamic values from the backend

| Variable in the view | Type | Where it comes from | Example | Used in |
|---|---|---|---|---|
| `$firstName` | `string` | First word of `$user->name` | `Sarah` | Both |
| `$email` | `string` | The app email is `$user->email`. The dashboard email is the dashboard account's `email` | `sarah@acmehealth.com` | Both |
| `$password` | `string` | The plain password from the service. Only its hash is stored | `Kx7mP2vNq9wR4t` | Both |
| `$organizationName` | `string` | `$organization->name` | `Acme Health` | Both |
| `$roleLabel` | `string` | `$role->label()` | `Admin` | Dashboard |
| `$signInUrl` | `string` | `config('organization.dashboard.url')` + `/login` | `https://dashboard.pivotirl.com.au/login` | Dashboard |
| `$sentAtText` | `string` | `now()` when the email is built, shown in `config('organization.mail.timezone')` | `1 Dec 2026, 08:16 +0530` | Both |
| `config('organization.mail.app_store_url')` | `string` | `.env` | `https://apps.apple.com/app/6760004980` | App |
| `config('organization.mail.play_store_url')` | `string` | `.env` | `https://play.google.com/store/apps/details?id=com.pivotirl.mobile` | App |

---

## 4. Settings from `.env`

The footer, logo, font and timezone use the `organization.mail` keys from section 3 of [forget_password_email_template.md](forget_password_email_template.md). Add that section first if it does not exist yet. These emails add the store links. Their defaults are the links already used in `resources/views/invite-fallback.blade.php`.

| Config key | Env key | Default | Used for |
|---|---|---|---|
| `organization.mail.app_store_url` | `PIVOT_APP_STORE_URL` | `https://apps.apple.com/app/6760004980` | "App Store" button in the app email |
| `organization.mail.play_store_url` | `PIVOT_PLAY_STORE_URL` | `https://play.google.com/store/apps/details?id=com.pivotirl.mobile` | "Google Play" button in the app email |

### `config/organization.php`

```php
'mail' => [
    'support_email' => env('ORGANIZATION_SUPPORT_EMAIL', 'support@pivot.app'),
    'help_url' => env('ORGANIZATION_HELP_URL'),
    'privacy_url' => env('ORGANIZATION_PRIVACY_URL'),
    'terms_url' => env('ORGANIZATION_TERMS_URL'),
    'logo_url' => MailUrl::fromEnv(env('ORGANIZATION_MAIL_LOGO_URL')), // null = embed public/assets/img/logo.png
    'font_url' => env('ORGANIZATION_MAIL_FONT_URL', 'https://fonts.bunny.net/css?family=bricolage-grotesque:400,500,600'),
    'timezone' => env('ORGANIZATION_MAIL_TIMEZONE', 'UTC'),
    'app_store_url' => env('PIVOT_APP_STORE_URL', 'https://apps.apple.com/app/6760004980'),
    'play_store_url' => env('PIVOT_PLAY_STORE_URL', 'https://play.google.com/store/apps/details?id=com.pivotirl.mobile'),
],
```

### `.env.example`

```dotenv
PIVOT_APP_STORE_URL=https://apps.apple.com/app/6760004980
PIVOT_PLAY_STORE_URL=https://play.google.com/store/apps/details?id=com.pivotirl.mobile
```

In `invite-fallback.blade.php`, replace the two hard-coded links with `@js(config('organization.mail.app_store_url'))` and `@js(config('organization.mail.play_store_url'))`, so the store links live in one place.

---

## 5. Shared layout component

`resources/views/components/organization-mail.blade.php`

Holds the `<head>`, the card, the logo row and the footer. Each email passes its own title, preview text and middle content, plus the mail message (`:message="$message ?? null"`) so the layout can embed `public/assets/img/logo.png` when `ORGANIZATION_MAIL_LOGO_URL` is empty. The snippet below is the original design; the committed component also has the `message` prop and the logo logic. Tables and inline styles are used because Gmail and Outlook drop most `<style>` rules.

```blade
@props(['title', 'preheader'])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $title }}</title>
    @if (config('organization.mail.font_url'))
        <link href="{{ config('organization.mail.font_url') }}" rel="stylesheet">
    @endif
</head>
<body style="margin:0; padding:0; background-color:#f4f6f3;">
<div style="display:none; max-height:0; overflow:hidden; opacity:0; color:transparent;">
    {{ $preheader }}
</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f6f3;">
    <tr>
        <td align="center" style="padding:48px 16px;">
            <table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" style="width:100%; max-width:560px; background-color:#ffffff; border-radius:12px;">
                <tr>
                    <td style="padding:44px 48px 40px; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif; color:#161d15;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td style="padding-right:10px; vertical-align:middle;">
                                    <img src="{{ config('organization.mail.logo_url') }}" width="32" height="32" alt="Pivot" style="display:block; width:32px; height:32px; border:0; border-radius:8px;">
                                </td>
                                <td style="vertical-align:middle; font-size:15px; font-weight:600; letter-spacing:-0.01em; color:#161d15;">
                                    Pivot for Organizations
                                </td>
                            </tr>
                        </table>

                        {{ $slot }}
                    </td>
                </tr>
            </table>

            <table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" style="width:100%; max-width:560px;">
                <tr>
                    <td style="padding:24px 48px 0; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif; font-size:12px; line-height:1.6; color:#6e7a6d;">
                        Pivot for Organizations · Need help?
                        <a href="mailto:{{ config('organization.mail.support_email') }}" style="color:#3b5838; font-weight:500; text-decoration:underline;">{{ config('organization.mail.support_email') }}</a>
                        @if (config('organization.mail.help_url') || config('organization.mail.privacy_url') || config('organization.mail.terms_url'))
                            <br>
                            @if (config('organization.mail.help_url'))
                                <a href="{{ config('organization.mail.help_url') }}" style="color:#6e7a6d; text-decoration:none; margin-right:14px;">Help centre</a>
                            @endif
                            @if (config('organization.mail.privacy_url'))
                                <a href="{{ config('organization.mail.privacy_url') }}" style="color:#6e7a6d; text-decoration:none; margin-right:14px;">Privacy</a>
                            @endif
                            @if (config('organization.mail.terms_url'))
                                <a href="{{ config('organization.mail.terms_url') }}" style="color:#6e7a6d; text-decoration:none;">Terms</a>
                            @endif
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
```

---

## 6. Credentials box component

`resources/views/components/organization-mail-credentials.blade.php`

The grey box with the email and the password. Both emails use it and put their own note in the slot.

```blade
@props(['email', 'password'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px; background-color:#f4f6f3; border-radius:12px;">
    <tr>
        <td align="center" style="padding:24px 24px 20px;">
            <p style="margin:0; font-size:11px; line-height:1.5; font-weight:500; letter-spacing:0.12em; text-transform:uppercase; color:#6e7a6d;">Email</p>
            <p style="margin:6px 0 0; font-size:17px; line-height:1.3; font-weight:500; color:#161d15;">{{ $email }}</p>
        </td>
    </tr>
    <tr>
        <td style="padding:0 24px;">
            <div style="height:1px; line-height:1px; font-size:1px; background-color:#e7eae6;">&nbsp;</div>
        </td>
    </tr>
    <tr>
        <td align="center" style="padding:20px 24px 28px;">
            <p style="margin:0; font-size:11px; line-height:1.5; font-weight:500; letter-spacing:0.12em; text-transform:uppercase; color:#6e7a6d;">Password</p>
            <p style="margin:8px 0 0; padding-left:0.06em; font-size:28px; line-height:1.2; font-weight:600; letter-spacing:0.06em; color:#161d15;">{{ $password }}</p>
            <p style="margin:12px 0 0; font-size:12px; line-height:1.5; color:#6e7a6d;">{{ $slot }}</p>
        </td>
    </tr>
</table>
```

Always print the password with `{{ }}`, never `{!! !!}`. It is plain text, not an image, so people can copy it and screen readers can read it.

---

## 7. Mail class

`app/Organization/Mail/OrganizationSignInDetailsMail.php`

One class for both emails, like `OrganizationDashboardPasswordMail` uses `$isSetup`. The role decides the view and the subject.

```php
<?php

namespace App\Organization\Mail;

use App\Models\User;
use App\Organization\Enums\OrganizationRole;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use RuntimeException;

class OrganizationSignInDetailsMail extends Mailable
{
    public string $firstName;

    public bool $isDashboard;

    public string $roleLabel;

    public ?string $signInUrl = null;

    public function __construct(
        public User $user,
        public string $email,
        public string $password,
        public string $organizationName,
        public OrganizationRole $role,
        public CarbonInterface $sentAt,
    ) {
        $this->firstName = Str::before($user->name, ' ');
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
}
```

Never put the password in the subject. Lock screens and notification previews show the subject.

The class in the repository is this sketch plus two safeguards: `queue()` throws a `LogicException`, so the mail can only be sent straight away, and `$password` is marked `#[SensitiveParameter]`, so it is hidden from stack traces. A queued mail would store its data, including the plain password, in the `jobs` table. If it must ever be queued, it also needs `Illuminate\Contracts\Queue\ShouldBeEncrypted` so Laravel encrypts that data.

---

## 8. HTML views

### App email: `resources/views/emails/organization-sign-in-details-app.blade.php`

```blade
<x-organization-mail
    title="Welcome to Pivot"
    preheader="Your email and password for the Pivot app. Keep them private."
>
    <h1 style="margin:40px 0 0; font-size:24px; line-height:1.25; font-weight:600; letter-spacing:-0.025em; color:#161d15;">
        Welcome to Pivot
    </h1>

    <p style="margin:12px 0 0; font-size:14px; line-height:1.6; color:#3a4639;">
        Hi {{ $firstName }}, <strong style="font-weight:500; color:#161d15;">{{ $organizationName }}</strong>
        has given you access to Pivot. Sign in to the Pivot app with the email and password below.
    </p>

    <x-organization-mail-credentials :email="$email" :password="$password">
        You can change it later inside the Pivot app
    </x-organization-mail-credentials>

    <p style="margin:28px 0 0; text-align:center; font-size:14px; line-height:1.6; font-weight:500; color:#161d15;">
        Don't have the Pivot app yet?
    </p>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:12px auto 0;">
        <tr>
            <td style="padding:0 6px;">
                <a href="{{ config('organization.mail.app_store_url') }}" style="display:block; width:128px; padding:9px 16px; background-color:#161d15; border-radius:8px; text-decoration:none; text-align:left; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif;">
                    <span style="display:block; font-size:10px; line-height:1.2; color:#c9d6c7;">Download on the</span>
                    <span style="display:block; font-size:17px; line-height:1.25; font-weight:600; color:#ffffff;">App Store</span>
                </a>
            </td>
            <td style="padding:0 6px;">
                <a href="{{ config('organization.mail.play_store_url') }}" style="display:block; width:128px; padding:9px 16px; background-color:#161d15; border-radius:8px; text-decoration:none; text-align:left; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif;">
                    <span style="display:block; font-size:10px; line-height:1.2; color:#c9d6c7;">Get it on</span>
                    <span style="display:block; font-size:17px; line-height:1.25; font-weight:600; color:#ffffff;">Google Play</span>
                </a>
            </td>
        </tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td style="padding:32px 0;">
                <div style="height:1px; line-height:1px; font-size:1px; background-color:#e7eae6;">&nbsp;</div>
            </td>
        </tr>
    </table>

    <p style="margin:0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Didn't expect this?</strong>
        You can ignore this email. If you keep getting these, let your organization's Pivot admin know.
    </p>
    <p style="margin:16px 0 0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Keep your password private.</strong>
        Pivot and your admins will never ask you for it.
    </p>

    <p style="margin:32px 0 0; font-size:12px; line-height:1.6; color:#6e7a6d;">
        Sent to <strong style="font-weight:500; color:#3a4639;">{{ $email }}</strong><br>
        {{ $sentAtText }}
    </p>
</x-organization-mail>
```

### Dashboard email: `resources/views/emails/organization-sign-in-details-dashboard.blade.php`

```blade
<x-organization-mail
    title="Your dashboard sign-in details"
    preheader="Your email and password for the Pivot for Organizations dashboard. Keep them private."
>
    <h1 style="margin:40px 0 0; font-size:24px; line-height:1.25; font-weight:600; letter-spacing:-0.025em; color:#161d15;">
        Your dashboard sign-in details
    </h1>

    <p style="margin:12px 0 0; font-size:14px; line-height:1.6; color:#3a4639;">
        Hi {{ $firstName }}, you now have <strong style="font-weight:500; color:#161d15;">{{ $roleLabel }}</strong>
        access to <strong style="font-weight:500; color:#161d15;">{{ $organizationName }}</strong>
        on Pivot for Organizations. Sign in to the dashboard to manage your organization.
    </p>

    <x-organization-mail-credentials :email="$email" :password="$password">
        You can change it later in the dashboard Settings.<br>
        Your Pivot app password stays the same.
    </x-organization-mail-credentials>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:28px auto 0;">
        <tr>
            <td align="center" bgcolor="#3b5838" style="border-radius:8px;">
                <a href="{{ $signInUrl }}" style="display:inline-block; padding:12px 24px; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif; font-size:14px; font-weight:500; color:#ffffff; text-decoration:none; border-radius:8px;">Sign in to the dashboard</a>
            </td>
        </tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td style="padding:32px 0;">
                <div style="height:1px; line-height:1px; font-size:1px; background-color:#e7eae6;">&nbsp;</div>
            </td>
        </tr>
    </table>

    <p style="margin:0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Didn't expect this?</strong>
        You can ignore this email. If you keep getting these, let your organization's Pivot admin know.
    </p>
    <p style="margin:16px 0 0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Keep your password private.</strong>
        Pivot and your admins will never ask you for it.
    </p>

    <p style="margin:32px 0 0; font-size:12px; line-height:1.6; color:#6e7a6d;">
        Sent to <strong style="font-weight:500; color:#3a4639;">{{ $email }}</strong><br>
        {{ $sentAtText }}
    </p>
</x-organization-mail>
```

---

## 9. Plain-text view

`resources/views/emails/organization-sign-in-details-text.blade.php`

```blade
Hi {{ $firstName }},

@if ($isDashboard)
You now have {{ $roleLabel }} access to {{ $organizationName }} on Pivot for Organizations. Sign in to the dashboard to manage your organization.
@else
{{ $organizationName }} has given you access to Pivot. Sign in to the Pivot app with the email and password below.
@endif

Email: {{ $email }}
Password: {{ $password }}

@if ($isDashboard)
You can change it later in the dashboard Settings. Your Pivot app password stays the same.

Sign in: {{ $signInUrl }}
@else
You can change it later inside the Pivot app.

Don't have the Pivot app yet?
App Store: {{ config('organization.mail.app_store_url') }}
Google Play: {{ config('organization.mail.play_store_url') }}
@endif

Didn't expect this? You can ignore this email. If you keep getting these, let your organization's Pivot admin know.

Keep your password private. Pivot and your admins will never ask you for it.

Sent to {{ $email }}
{{ $sentAtText }}

Need help? {{ config('organization.mail.support_email') }}
```

---

## 10. Creating the password and sending it

`app/Organization/Services/OrganizationSignInDetailsService.php`, called by `OrganizationDashboardProvisioningService`.

### When it runs

`OrganizationDashboardProvisioningService::provision($user, $organization, $role, $actor)` creates the dashboard account (or finds it) and decides which first-time email to send. The email is sent with `DB::afterCommit`, so nothing goes out until the role change is saved, and inside `rescue()`, so an email problem never undoes the role change.

| Caller | Passes | First-time email |
|---|---|---|
| `RoleAssignmentService::assign()` (`POST /organizations/{organization}/roles`) with `ORG_OWNER`, `ORG_ADMIN` or `ORG_ANALYST` | Organization, role, the admin who assigned it | **Sign-in details** |
| `CorporateOnboardingService` when an invitation for one of those roles is accepted | Organization, role, the inviter (the invitee if the inviter no longer exists) | **Sign-in details** |
| `PivotRoleService::grant()` (Pivot staff role) | No organization | Setup link, as before |
| `organization:dashboard-provision` (with or without `--resend`) | No organization | Setup link, as before |

Nothing is sent when the account already has a password or is disabled. `ORG_MEMBER` never reaches this service, and the service refuses it with an `InvalidArgumentException` if called directly. App passwords (`users.password`) are never changed.

### What `sendDashboardDetails()` does

1. **Checks the mailer** with `ResetCodeMailGuard`, the same rule as reset codes. The `log` and `array` mailers (or a `failover` or `roundrobin` chain containing them) would write the password to `storage/logs` or drop the email. With them, no password is generated and the setup link is sent instead. Outside `production` and `staging` a developer can allow them with `ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER=true`; in `production` and `staging` they are always refused.
2. **Generates the password:** 14 characters picked with `random_int()` from `ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789` (about 81 bits).
3. **Saves it** in a transaction that locks the account row and checks again that the account still has no password and is not disabled. `setPassword()` stores only the hash (the `hashed` cast) and sets `password_set_at`. The account's dashboard tokens are revoked.
4. **Sends `OrganizationSignInDetailsMail`** (dashboard template) to the dashboard account's email, straight away.
5. **On success:** deletes any outstanding setup or reset link for the account, records `AuditAction::SIGN_IN_DETAILS_SENT` (`organization_dashboard.sign_in_details_sent`) with the organization, the account as target, the actor, and metadata `{"role": "...", "sign_in_to": "dashboard"}`, and returns `true`. If the audit write fails, nothing is undone: the email is already out.
6. **On failure** (the mailer throws, or the email cannot be built, for example when `ORGANIZATION_DASHBOARD_URL` is missing): removes the password again with `clearPasswordIfUnchanged()`, which only clears it if the stored hash is still the one just set, so a password set in the meantime is kept. The account is back to pending setup, and forgot-password sends the person a setup link. No audit record is written. A warning is logged with the account, user and organization ids, the role, the error class and `password_cleared`. The function returns `false`.

If saving the password fails, nothing is sent, no audit record is written, and a warning with the error class is logged.

### What is never exposed

- The plain password exists only in memory and in the email. It is never stored, logged, put in audit metadata or in the subject.
- Failure logs contain identifiers and the error class only, not the error text, because transport and database errors can contain message or query details.
- Database errors while saving or clearing the password are caught by the service and not reported, because their SQL would contain the password hash.

**Why not `Str::password()`:** the password is shown in the brand font, where `I`, `l` and `1`, and `O` and `0`, look almost the same. `Str::password()` cannot leave characters out, so the service picks from a set without them. `random_int()` is a secure random source. The generated password does not have to meet the reset-form rules (12+ characters with mixed case, a number and a symbol): those rules apply when a person chooses a password, not to this one.

**Not implemented:** resending sign-in details on request (an admin can't trigger a new password; the person uses forgot-password), and the app email for `ORG_MEMBER` (see the Status note at the top).

**Changing the password later:** the person can use forgot-password (an emailed reset code) at any time. The dashboard's Settings password form (`resources/js/features/settings/components/password-section.tsx` in `pivot-corporate`) still has to be connected to the API.

---

## 11. Safety checklist

| Rule | Why |
|---|---|
| Store only the hash | The `hashed` cast on both `password` columns already does this. Never save the plain password anywhere else |
| Never reset an existing app user's password | Section 1. They would lose access with the password they use today. The service refuses `ORG_MEMBER` |
| Never put the password in the subject, logs or audit metadata | Subjects show on lock screens. Logs and audit rows are read by many people. Failure logs carry ids and the error class only |
| No sign-in details through the `log` or `array` mailer | They write the whole email, password included, to `storage/logs`, or drop it. `ResetCodeMailGuard` enforces this and the setup link is sent instead |
| The mail is never queued | A queued job stores the plain password in the `jobs` table. `OrganizationSignInDetailsMail::queue()` throws |
| Send the mail after the role change commits and the password is saved | A rolled-back role change sends nothing, and if saving fails no email goes out with a password that does not work |
| Remove the password if the email fails | Nobody knows it, so the account goes back to pending setup and forgot-password still works |

---

## 12. Tests

`tests/Feature/Organization/OrganizationSignInDetailsMailTest.php` checks the emails themselves. A shortened version (the real file has more cases, such as escaping, store links and the queue guard, and renders without a database):

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Mail\OrganizationSignInDetailsMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationSignInDetailsMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'organization.dashboard.url' => 'https://dashboard.pivot.test',
            'organization.mail.app_store_url' => 'https://apps.apple.com/app/test',
            'organization.mail.play_store_url' => 'https://play.google.com/store/apps/details?id=test',
        ]);
    }

    public function test_a_member_gets_the_app_email_with_store_links(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_MEMBER);

        $mail->assertHasSubject('Welcome to Pivot: your sign-in details');
        $mail->assertSeeInHtml('Kx7mP2vNq9wR4t');
        $mail->assertSeeInHtml('sarah@acmehealth.com');
        $mail->assertSeeInHtml('https://apps.apple.com/app/test');
        $mail->assertSeeInHtml('https://play.google.com/store/apps/details?id=test');
        $mail->assertDontSeeInHtml('https://dashboard.pivot.test/login');
        $mail->assertSeeInText('Password: Kx7mP2vNq9wR4t');
    }

    public function test_an_analyst_gets_the_dashboard_email_with_their_role(): void
    {
        $mail = $this->mailFor(OrganizationRole::ORG_ANALYST);

        $mail->assertHasSubject('Your Pivot for Organizations dashboard sign-in details');
        $mail->assertSeeInHtml('Kx7mP2vNq9wR4t');
        $mail->assertSeeInHtml('Analyst');
        $mail->assertSeeInHtml('https://dashboard.pivot.test/login');
        $mail->assertDontSeeInHtml('https://apps.apple.com/app/test');
    }

    private function mailFor(OrganizationRole $role): OrganizationSignInDetailsMail
    {
        return new OrganizationSignInDetailsMail(
            user: User::factory()->create(['name' => 'Sarah Perera', 'email' => 'sarah@acmehealth.com']),
            email: 'sarah@acmehealth.com',
            password: 'Kx7mP2vNq9wR4t',
            organizationName: 'Acme Health',
            role: $role,
            sentAt: now(),
        );
    }
}
```

`tests/Feature/Organization/OrganizationSignInDetailsServiceTest.php` checks sending (scratch database only):

- Assigning an admin or analyst role sends one dashboard email. The 14-character password in it signs in to the dashboard, the stored value is a hash, and `users.password` does not change.
- Accepting an admin invitation sends it too, with the inviter as the audit actor.
- The audit row has the organization, actor, target and `{role, sign_in_to}`, and no password. An old setup link is deleted.
- The email waits for the transaction to commit, and a rolled-back transaction sends and stores nothing.
- A failing mail transport, or a missing dashboard URL, leaves the account pending setup with no audit row, the role is still assigned, and forgot-password still works. The log has the error class but no password or error text.
- A failure to save or to clear the password is logged, not thrown or reported. A password set by someone else is never cleared.
- The `array` mailer without the opt-in, and the `log` mailer in production even with it, send the setup link instead.
- Accounts with a password, disabled accounts, `ORG_MEMBER`, Pivot staff roles and `provisionExisting --resend` keep their behaviour.

To look at the emails in a browser while building them, return the mailable from routes that exist only locally:

```php
if (app()->isLocal()) {
    Route::get('/mail-preview/sign-in-details/{role}', fn (string $role) => new OrganizationSignInDetailsMail(
        user: User::firstOrFail(),
        email: 'sarah@acmehealth.com',
        password: 'Kx7mP2vNq9wR4t',
        organizationName: 'Acme Health',
        role: OrganizationRole::from($role),
        sentAt: now(),
    ));
}
```

Open `/mail-preview/sign-in-details/ORG_MEMBER` and `/mail-preview/sign-in-details/ORG_ADMIN`.

---

## 13. Email client notes

Fonts, rounded corners, the logo, dark mode and width behave as described in section 9 of [forget_password_email_template.md](forget_password_email_template.md). Notes specific to these emails:

| Topic | What happens |
|---|---|
| Password font | Bricolage Grotesque where the client loads web fonts, otherwise Helvetica or Arial. The password has no look-alike characters, so it reads correctly in all of them |
| Store buttons | Built from text and a dark background, so they show in every client, even with images turned off. If marketing wants Apple's and Google's official badge images instead, download them from the Apple and Google badge pages, host the PNGs on the dashboard domain, and follow their size and spacing rules |
| Store links on a phone | The App Store link opens the App Store on iPhone, and the Google Play link opens Google Play on Android |
| Green button | The background sits on the table cell (`bgcolor`), so Outlook on Windows still shows a green button |

---

## 14. Done when

- [ ] Adding someone as a member sends no app email, and their Pivot app password does not change. (The app email is not sent; see Status.)
- [ ] Adding an owner, admin or analyst who has no dashboard password sends the dashboard email with their role. The email and password in it sign in to the dashboard.
- [ ] If that email cannot be sent, the account stays pending setup, no audit row is written, and forgot-password works.
- [ ] With the `log` or `array` mailer on staging or production, new dashboard staff get the setup link instead.
- [ ] The App Store and Google Play buttons open the right store pages, and changing `PIVOT_APP_STORE_URL` or `PIVOT_PLAY_STORE_URL` changes them with no code change.
- [ ] The password is not in the subject, logs, audit metadata or the `jobs` table.
- [ ] Every line, including the password, uses Bricolage Grotesque in clients that load web fonts.
- [ ] Both emails look like their designs in Gmail (web and phone), Apple Mail and Outlook.
- [ ] The feature tests pass.
