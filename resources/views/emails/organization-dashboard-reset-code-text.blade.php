@php
    // Plain text is not HTML, so values are printed as they are, not HTML-escaped.
    // Line breaks and tabs are collapsed so a value cannot add lines or fake sections to the email.
    $plain = fn ($value) => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
@endphp
Hi {!! $plain($firstName) !!},

We received a request to reset the password for your {!! $plain($organizationName ?? 'Pivot for Organizations') !!} staff account. Enter this code on the reset page to choose a new password.

Your code: {!! $code !!}

It expires in {!! $plain($expiresInMinutes) !!} minutes and can be used once.

Didn't request this? You can ignore this email and your password won't change. If you keep getting these, let your organization's Pivot admin know.

Keep this code private. Pivot and your admins will never ask you for it.

Requested for {!! $plain($account->email) !!}
{!! $plain($requestedAtText) !!}{!! $requestDetails ? ' · '.$plain($requestDetails) : '' !!}

Need help? {!! $plain(config('organization.mail.support_email')) !!}
