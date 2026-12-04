@props(['title', 'preheader', 'message' => null])
@php
    // ORGANIZATION_MAIL_LOGO_URL (a valid absolute https:// URL) wins when it is set. Otherwise the
    // logo is embedded in the email itself (an inline cid: image), which needs the mail message, so a
    // view rendered without one, or a missing logo file, leaves the logo out.
    $logoUrl = \App\Organization\Support\MailUrl::https(config('organization.mail.logo_url'));
    $logoFile = public_path('assets/img/logo.png');

    if ($logoUrl === null && $message instanceof \Illuminate\Mail\Message && is_file($logoFile)) {
        $logoUrl = $message->embed($logoFile);
    }
@endphp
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
                                @if ($logoUrl)
                                    <td style="padding-right:10px; vertical-align:middle;">
                                        <img src="{{ $logoUrl }}" width="32" height="32" alt="Pivot" style="display:block; width:32px; height:32px; border:0; border-radius:8px;">
                                    </td>
                                @endif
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
