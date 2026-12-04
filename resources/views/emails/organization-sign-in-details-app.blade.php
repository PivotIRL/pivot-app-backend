<x-organization-mail
    title="Welcome to Pivot"
    preheader="Your email and password for the Pivot app. Keep them private."
    :message="$message ?? null"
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

    {{-- A store button is shown only when its URL is set, and the whole block is left out when neither is. --}}
    @if (config('organization.mail.app_store_url') || config('organization.mail.play_store_url'))
        <p style="margin:28px 0 0; text-align:center; font-size:14px; line-height:1.6; font-weight:500; color:#161d15;">
            Don't have the Pivot app yet?
        </p>
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:12px auto 0;">
            <tr>
                @if (config('organization.mail.app_store_url'))
                    <td style="padding:0 6px;">
                        <a href="{{ config('organization.mail.app_store_url') }}" style="display:block; width:128px; padding:9px 16px; background-color:#161d15; border-radius:8px; text-decoration:none; text-align:left; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif;">
                            <span style="display:block; font-size:10px; line-height:1.2; color:#c9d6c7;">Download on the</span>
                            <span style="display:block; font-size:17px; line-height:1.25; font-weight:600; color:#ffffff;">App Store</span>
                        </a>
                    </td>
                @endif
                @if (config('organization.mail.play_store_url'))
                    <td style="padding:0 6px;">
                        <a href="{{ config('organization.mail.play_store_url') }}" style="display:block; width:128px; padding:9px 16px; background-color:#161d15; border-radius:8px; text-decoration:none; text-align:left; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif;">
                            <span style="display:block; font-size:10px; line-height:1.2; color:#c9d6c7;">Get it on</span>
                            <span style="display:block; font-size:17px; line-height:1.25; font-weight:600; color:#ffffff;">Google Play</span>
                        </a>
                    </td>
                @endif
            </tr>
        </table>
    @endif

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
