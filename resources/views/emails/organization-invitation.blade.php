<x-organization-mail
    :title="'Join '.$organization->name.' on Pivot'"
    :preheader="'Open this email on your phone to join '.$organization->name.' on Pivot. The invitation expires on '.$expiresAtText.'.'"
    :message="$message ?? null"
>
    <h1 style="margin:40px 0 0; font-size:24px; line-height:1.25; font-weight:600; letter-spacing:-0.025em; color:#161d15;">
        You're invited to join {{ $organization->name }}
    </h1>

    <p style="margin:12px 0 0; font-size:14px; line-height:1.6; color:#3a4639;">
        Hi, <strong style="font-weight:500; color:#161d15;">{{ $organization->name }}</strong>
        has invited you to join them on Pivot. Open this email on your phone, tap the button below and sign in to the
        Pivot app (or create an account) with this email address to accept.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px;">
        <tr>
            <td align="center" style="padding:28px 24px; background-color:#f4f6f3; border-radius:12px;">
                <p style="margin:0; font-size:11px; line-height:1.5; font-weight:500; letter-spacing:0.12em; text-transform:uppercase; color:#6e7a6d;">Invitation code</p>
                <p style="margin:10px 0 0; padding-left:0.18em; font-size:36px; line-height:1; font-weight:600; letter-spacing:0.18em; color:#161d15;">{{ $code }}</p>
                <p style="margin:12px 0 0; font-size:12px; line-height:1.5; color:#6e7a6d;">
                    If the button doesn't open the app, enter this code in the app<br>
                    Expires {{ $expiresAtText }}
                </p>
            </td>
        </tr>
    </table>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:28px auto 0;">
        <tr>
            <td align="center" bgcolor="#3b5838" style="border-radius:8px;">
                <a href="{{ $link }}" style="display:inline-block; padding:12px 24px; font-family:'Bricolage Grotesque', Helvetica, Arial, sans-serif; font-size:14px; font-weight:500; color:#ffffff; text-decoration:none; border-radius:8px;">Accept invitation</a>
            </td>
        </tr>
    </table>

    <x-organization-mail-store-buttons />

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td style="padding:32px 0;">
                <div style="height:1px; line-height:1px; font-size:1px; background-color:#e7eae6;">&nbsp;</div>
            </td>
        </tr>
    </table>

    <p style="margin:0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Didn't expect this?</strong>
        You can ignore this email. Nothing changes until you accept.
    </p>
    <p style="margin:16px 0 0; font-size:14px; line-height:1.6; color:#6e7a6d;">
        <strong style="font-weight:500; color:#161d15;">Only for you.</strong>
        This invitation works only with the Pivot account for {{ $email }}.
    </p>

    <p style="margin:32px 0 0; font-size:12px; line-height:1.6; color:#6e7a6d;">
        Sent to <strong style="font-weight:500; color:#3a4639;">{{ $email }}</strong><br>
        {{ $sentAtText }}
    </p>
</x-organization-mail>
