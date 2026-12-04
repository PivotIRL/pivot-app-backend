# Organization Dashboard · Password Reset Code Email

**Goal:** When a staff member of an organization forgets their Organization Dashboard password, send them a 6-digit code by email. They enter the code on the dashboard's reset page and choose a new password. This document holds the exact Blade template for that email, the values the backend must pass in, and the settings that live in `.env`.

---

## 1. Files

| Action | File |
|---|---|
| Add | `app/Organization/Mail/OrganizationDashboardResetCodeMail.php` |
| Add | `resources/views/emails/organization-dashboard-reset-code.blade.php` (HTML) |
| Add | `resources/views/emails/organization-dashboard-reset-code-text.blade.php` (plain text) |
| Change | `config/organization.php`: add the `mail` section and `dashboard.reset_code_ttl_minutes` |
| Change | `.env.example`, `.env`, staging and production env: add the new keys |
| Add | `app/Organization/Services/OrganizationDashboardResetCodeService.php` and the two `password-reset` endpoints: send the code email (section 7). The link email and `OrganizationDashboardPasswordService` stay for the existing endpoints |
| Add | `tests/Feature/OrganizationDashboardResetCodeMailTest.php` |

The existing `OrganizationDashboardPasswordMail` (link email) stays for **first-time setup** (`$isSetup = true`). Only the **reset** flow moves to the code.

---

## 2. Dynamic values from the backend

These change for every email. The mail class receives them or works them out.

| Variable in the view | Type | Where it comes from | Example | When it is missing |
|---|---|---|---|---|
| `$firstName` | `string` | First word of `$account->user->name` | `Sarah` | Never missing |
| `$account->email` | `string` | `OrganizationDashboardAccount::email` | `sarah@acmehealth.com` | Never missing |
| `$organizationName` | `?string` | The organization in the user's `organizationRoleAssignments`, when there is exactly one | `Acme Health` | The text says "your Pivot for Organizations staff account" |
| `$code` | `string` | The 6-digit code the reset flow generates and stores (hashed) | `482916` | Never missing |
| `$expiresInMinutes` | `int` | `config('organization.dashboard.reset_code_ttl_minutes')`, the same value used to validate the code | `10` | Never missing |
| `$requestedAtText` | `string` | `now()` taken when the request arrives, shown in `config('organization.mail.timezone')` | `1 Dec 2026, 14:32 +0530` | Never missing |
| `$requestDetails` | `string` | Device, location and IP address joined with ` · `, skipping empty ones | `Chrome on macOS · Colombo, Sri Lanka · 203.0.113.7` | The line shows only the time |

**Device and location:** no user-agent parser or GeoIP package is installed yet, so pass `null` for both for now. The email then shows the time and the IP address. If a package is approved later, pass its result and the layout already handles it.

**Request data must be read before `defer()`.** `requestLink()` sends mail after the response, so read `now()` and `request()->ip()` first and pass them into the closure.

---

## 3. Settings from `.env` (change without touching code)

Support email, links, logo and timezone are read from config, so each environment can change them in its env file. After changing them on a server, run `php artisan config:clear` (or `config:cache` if config is cached).

| Config key | Env key | Default | Used for |
|---|---|---|---|
| `organization.mail.support_email` | `ORGANIZATION_SUPPORT_EMAIL` | `support@pivot.app` | "Need help?" link in the footer |
| `organization.mail.help_url` | `ORGANIZATION_HELP_URL` | none (link hidden) | "Help centre" footer link |
| `organization.mail.privacy_url` | `ORGANIZATION_PRIVACY_URL` | none (link hidden) | "Privacy" footer link |
| `organization.mail.terms_url` | `ORGANIZATION_TERMS_URL` | none (link hidden) | "Terms" footer link |
| `organization.mail.logo_url` | `ORGANIZATION_MAIL_LOGO_URL` | Empty: `public/assets/img/logo.png` is embedded in the email | Optional override for the logo at the top. Must be a public absolute `https://` URL |
| `organization.mail.font_url` | `ORGANIZATION_MAIL_FONT_URL` | Bunny Fonts, Bricolage Grotesque 400/500/600 | Brand font for clients that load web fonts |
| `organization.mail.timezone` | `ORGANIZATION_MAIL_TIMEZONE` | `UTC` | Timezone of the "requested at" time |
| `organization.dashboard.reset_code_ttl_minutes` | `ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES` | `10` | Code lifetime, shown in the email and used when checking the code |

The sender name and address stay in the existing `MAIL_FROM_NAME` and `MAIL_FROM_ADDRESS`. Set `MAIL_FROM_NAME="Pivot for Organizations"`.

### `config/organization.php`

```php
<?php

return [

    'dashboard' => [
        'url' => env('ORGANIZATION_DASHBOARD_URL'),

        'token_ttl_minutes' => (int) env('ORGANIZATION_DASHBOARD_TOKEN_TTL_MINUTES', 720),

        'reset_code_ttl_minutes' => (int) env('ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES', 10),
    ],

    'mail' => [
        'support_email' => env('ORGANIZATION_SUPPORT_EMAIL', 'support@pivot.app'),
        'help_url' => env('ORGANIZATION_HELP_URL'),
        'privacy_url' => env('ORGANIZATION_PRIVACY_URL'),
        'terms_url' => env('ORGANIZATION_TERMS_URL'),
        'logo_url' => MailUrl::fromEnv(env('ORGANIZATION_MAIL_LOGO_URL')), // null = embed public/assets/img/logo.png
        'font_url' => env('ORGANIZATION_MAIL_FONT_URL', 'https://fonts.bunny.net/css?family=bricolage-grotesque:400,500,600'),
        'timezone' => env('ORGANIZATION_MAIL_TIMEZONE', 'UTC'),
    ],

    'demo' => [
        'password' => env('ORGANIZATION_DEMO_PASSWORD'),
    ],

];
```

Keep the existing comments in this file as they are. The snippet only shows the new keys in place.

### `.env.example`

```dotenv
ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES=10
ORGANIZATION_SUPPORT_EMAIL=support@pivot.app
ORGANIZATION_HELP_URL=
ORGANIZATION_PRIVACY_URL=
ORGANIZATION_TERMS_URL=
ORGANIZATION_MAIL_LOGO_URL=
ORGANIZATION_MAIL_TIMEZONE=UTC
```

`ORGANIZATION_MAIL_LOGO_URL` can stay empty. The shared layout (`resources/views/components/organization-mail.blade.php`) then embeds `public/assets/img/logo.png` in the email as an inline image (`cid:`), so the logo shows in every environment, including local, without hosting it anywhere. Each view passes the mail message to the layout (`:message="$message ?? null"`) so it can embed the file. Set the variable only to load the logo from a public `https://` URL instead; a value that is not a valid `https://` URL is ignored and the file is embedded.

---

## 4. Mail class

`app/Organization/Mail/OrganizationDashboardResetCodeMail.php`

```php
<?php

namespace App\Organization\Mail;

use App\Organization\Models\OrganizationDashboardAccount;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

class OrganizationDashboardResetCodeMail extends Mailable
{
    public string $firstName;

    public int $expiresInMinutes;

    public function __construct(
        public OrganizationDashboardAccount $account,
        public string $code,
        public ?string $organizationName,
        public CarbonInterface $requestedAt,
        public ?string $ipAddress = null,
        public ?string $device = null,
        public ?string $location = null,
    ) {
        $this->firstName = Str::before($account->user->name, ' ');
        $this->expiresInMinutes = config('organization.dashboard.reset_code_ttl_minutes');
    }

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
}
```

Never put the code in the subject. Lock screens and notification previews show the subject.

---

## 5. HTML view

`resources/views/emails/organization-dashboard-reset-code.blade.php`

The layout uses tables and inline styles because Gmail and Outlook drop most `<style>` rules. Colors and type match the dashboard (`resources/css/app.css` in `pivot-corporate`).

```blade
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>Reset your password</title>
    @if (config('organization.mail.font_url'))
        <link href="{{ config('organization.mail.font_url') }}" rel="stylesheet">
    @endif
</head>
<body style="margin:0; padding:0; background-color:#f4f6f3;">
<div style="display:none; max-height:0; overflow:hidden; opacity:0; color:transparent;">
    Your code expires in {{ $expiresInMinutes }} minutes. Never share it with anyone.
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
                                    {{-- The shared layout uses ORGANIZATION_MAIL_LOGO_URL when set, otherwise $message->embed(public_path('assets/img/logo.png')). --}}
                                    <img src="{{ config('organization.mail.logo_url') }}" width="32" height="32" alt="Pivot" style="display:block; width:32px; height:32px; border:0; border-radius:8px;">
                                </td>
                                <td style="vertical-align:middle; font-size:15px; font-weight:600; letter-spacing:-0.01em; color:#161d15;">
                                    Pivot for Organizations
                                </td>
                            </tr>
                        </table>

                        <h1 style="margin:40px 0 0; font-size:24px; line-height:1.25; font-weight:600; letter-spacing:-0.025em; color:#161d15;">
                            Reset your password
                        </h1>

                        <p style="margin:12px 0 0; font-size:14px; line-height:1.6; color:#3a4639;">
                            Hi {{ $firstName }}, we received a request to reset the password for your
                            @if ($organizationName)
                                <strong style="font-weight:500; color:#161d15;">{{ $organizationName }}</strong> staff account.
                            @else
                                Pivot for Organizations staff account.
                            @endif
                            Enter this code on the reset page to choose a new password.
                        </p>

                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px;">
                            <tr>
                                <td align="center" style="padding:28px 24px; background-color:#f4f6f3; border-radius:12px;">
                                    <p style="margin:0; padding-left:0.18em; font-size:36px; line-height:1; font-weight:600; letter-spacing:0.18em; color:#161d15;">{{ $code }}</p>
                                    <p style="margin:12px 0 0; font-size:12px; line-height:1.5; color:#6e7a6d;">
                                        Expires in {{ $expiresInMinutes }} minutes · Can be used once
                                    </p>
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
                            <strong style="font-weight:500; color:#161d15;">Didn't request this?</strong>
                            You can ignore this email and your password won't change. If you keep getting these, let your organization's Pivot admin know.
                        </p>
                        <p style="margin:16px 0 0; font-size:14px; line-height:1.6; color:#6e7a6d;">
                            <strong style="font-weight:500; color:#161d15;">Keep this code private.</strong>
                            Pivot and your admins will never ask you for it.
                        </p>

                        <p style="margin:32px 0 0; font-size:12px; line-height:1.6; color:#6e7a6d;">
                            Requested for <strong style="font-weight:500; color:#3a4639;">{{ $account->email }}</strong><br>
                            {{ $requestedAtText }}@if ($requestDetails) · {{ $requestDetails }}@endif
                        </p>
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

## 6. Plain-text view

`resources/views/emails/organization-dashboard-reset-code-text.blade.php`

Some clients, screen readers and spam filters use this version.

```blade
Hi {{ $firstName }},

We received a request to reset the password for your {{ $organizationName ?? 'Pivot for Organizations' }} staff account. Enter this code on the reset page to choose a new password.

Your code: {{ $code }}

It expires in {{ $expiresInMinutes }} minutes and can be used once.

Didn't request this? You can ignore this email and your password won't change. If you keep getting these, let your organization's Pivot admin know.

Keep this code private. Pivot and your admins will never ask you for it.

Requested for {{ $account->email }}
{{ $requestedAtText }}{{ $requestDetails ? ' · '.$requestDetails : '' }}

Need help? {{ config('organization.mail.support_email') }}
```

---

## 7. Sending it

The code flow is `App\Organization\Services\OrganizationDashboardResetCodeService`, behind two new public endpoints. The link-based `forgot-password` and `reset-password` endpoints and `OrganizationDashboardPasswordService` keep working as before, and first-time setup still uses the setup link.

| Endpoint | Purpose |
|---|---|
| `POST /api/v1/organization/auth/password-reset/request` | Body: `email`. Always returns 200 `If a dashboard account exists for this email, instructions have been sent.` |
| `POST /api/v1/organization/auth/password-reset/confirm` | Body: `email`, `code` (6 digits), `password`, `password_confirmation`. Returns 200 `Your password has been set. Please sign in.` or 422 `This reset code is invalid or has expired. Request a new code.` |

What happens after a request (after the response, in one `defer()`):

- **Unknown or disabled account:** nothing.
- **Account with no password yet (first-time setup):** the existing setup-link email. No code is issued.
- **Active account:** a code is issued and this email is sent. The code is `random_int(0, 999999)` padded to 6 digits. Only its keyed hash (HMAC-SHA256 with the app key, bound to the account) is stored in `organization_dashboard_reset_codes`, one row per account. A new code replaces the old one.
- **Time and IP** are read before `defer()`, because the request is gone when the callback runs.

Limits and safeguards:

- The code lasts `organization.dashboard.reset_code_ttl_minutes` (default 10), the same value shown in the email.
- 5 wrong codes (`reset_code_max_attempts`) lock the code. A used, locked or expired code is deleted.
- A new code is not issued within 60 seconds (`reset_code_resend_seconds`) of the last one.
- Requests: 5 an hour per email and IP, 20 an hour per IP, 10 an hour per email. Confirms: 10 a minute per email and IP, 10 a minute per IP, 30 an hour per email.
- Codes are never issued through the `log` or `array` mailer, or a `failover` or `roundrobin` chain that contains them, unless `ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER=true` is set. That setting defaults to false and is for a developer machine only. It can allow `log` or `array` only when `APP_ENV` is not `production` or `staging`: those two environments always reject `log` and `array`, even when the setting is true. The dashboard sign-in details email ([invitation_email_template.md](invitation_email_template.md), section 10) follows the same rule. Setup and reset-link emails are not affected by this rule.
- The settings are `ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES` (10), `..._MAX_ATTEMPTS` (5) and `..._RESEND_SECONDS` (60). A blank or invalid value keeps the default.
- The `code` field must be sent as a JSON string (`"012345"`), not a number, so leading zeros are kept. A non-string `code` is rejected with a 422 field error and does not count as an attempt.
- A successful code reset also deletes any outstanding link token, and a successful link reset deletes any outstanding code. Only dashboard tokens are revoked.
- Audit actions: `organization_dashboard.reset_code_sent` (the mail transport accepted the message), `organization_dashboard.reset_code_locked`, and the existing `organization_dashboard.password_reset` with `method: code`. The code is never logged or stored in audit metadata.
- If an older code's email is delayed past a newer code's, it can arrive last. Only the newest code works, so use the most recent email.

---

## 8. Test

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use App\Organization\Mail\OrganizationDashboardResetCodeMail;
use App\Organization\Models\OrganizationDashboardAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationDashboardResetCodeMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_shows_the_code_name_organization_and_support_email(): void
    {
        config([
            'organization.dashboard.reset_code_ttl_minutes' => 10,
            'organization.mail.support_email' => 'help@pivot.test',
        ]);

        $user = User::factory()->create(['name' => 'Sarah Perera']);
        $account = OrganizationDashboardAccount::forceCreate(['user_id' => $user->id, 'email' => 'sarah@acmehealth.com']);

        $mail = new OrganizationDashboardResetCodeMail(
            account: $account,
            code: '482916',
            organizationName: 'Acme Health',
            requestedAt: now(),
            ipAddress: '203.0.113.7',
        );

        $mail->assertHasSubject('Your Pivot for Organizations password reset code');
        $mail->assertSeeInHtml('482916');
        $mail->assertSeeInHtml('Hi Sarah,');
        $mail->assertSeeInHtml('Acme Health');
        $mail->assertSeeInHtml('Expires in 10 minutes');
        $mail->assertSeeInHtml('help@pivot.test');
        $mail->assertSeeInText('Your code: 482916');
        $mail->assertDontSeeInHtml('Help centre');
    }
}
```

If the repository has a factory for `OrganizationDashboardAccount`, use it in place of `forceCreate`.

---

## 9. Email client notes

| Topic | What happens |
|---|---|
| Font | Apple Mail, iOS Mail and some Outlook versions load Bricolage Grotesque. Gmail and older Outlook versions fall back to Helvetica or Arial. The layout works with both |
| Rounded corners | Outlook on Windows shows square corners. That is fine |
| Logo | Embedded by default (`public/assets/img/logo.png`, an inline `cid:` image), which shows without hosting; some clients list it as an attachment. An override URL must be a public `https://` image; SVG and `localhost` images do not show in most clients |
| Dark mode | `color-scheme: light` asks clients to keep the light design. Some clients still invert colors, and the contrast stays readable |
| Code | Plain text, not an image, so people can copy it and screen readers can read it |
| Width | 560px, which shrinks on phones through `width:100%; max-width:560px` |

---

## 10. Done when

- [ ] Requesting a reset for an active staff account sends this email with a working code.
- [ ] Requesting a reset for an unknown or disabled email sends nothing, and the API response is the same.
- [ ] Changing `ORGANIZATION_SUPPORT_EMAIL` or the footer URLs in `.env` and clearing config changes the email with no code change.
- [ ] Changing `ORGANIZATION_DASHBOARD_RESET_CODE_TTL_MINUTES` changes both the email text and how long the code works.
- [ ] Footer links with no URL set are hidden.
- [ ] The email looks like the design in Gmail (web and phone), Apple Mail and Outlook.
- [ ] The feature test passes.
