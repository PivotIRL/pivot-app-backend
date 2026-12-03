@php
    // Plain text is not HTML, so values are printed as they are, not HTML-escaped.
    // Line breaks and tabs are collapsed so a value cannot add lines or fake sections to the email.
    $plain = fn ($value) => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));
@endphp
Hi {!! $plain($firstName) !!},

@if ($isDashboard)
You now have {!! $plain($roleLabel) !!} access to {!! $plain($organizationName) !!} on Pivot for Organizations. Sign in to the dashboard to manage your organization.
@else
{!! $plain($organizationName) !!} has given you access to Pivot. Sign in to the Pivot app with the email and password below.
@endif

Email: {!! $plain($email) !!}
Password: {!! $password !!}

@if ($isDashboard)
You can change it later in the dashboard Settings. Your Pivot app password stays the same.

Sign in: {!! $plain($signInUrl) !!}
@else
You can change it later inside the Pivot app.

@if (config('organization.mail.app_store_url') || config('organization.mail.play_store_url'))
Don't have the Pivot app yet?
@if (config('organization.mail.app_store_url'))
App Store: {!! $plain(config('organization.mail.app_store_url')) !!}
@endif
@if (config('organization.mail.play_store_url'))
Google Play: {!! $plain(config('organization.mail.play_store_url')) !!}
@endif
@endif
@endif

Didn't expect this? You can ignore this email. If you keep getting these, let your organization's Pivot admin know.

Keep your password private. Pivot and your admins will never ask you for it.

Sent to {!! $plain($email) !!}
{!! $plain($sentAtText) !!}

Need help? {!! $plain(config('organization.mail.support_email')) !!}
