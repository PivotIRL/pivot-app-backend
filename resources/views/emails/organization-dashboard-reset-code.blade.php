<x-organization-mail
    title="Reset your password"
    :preheader="'Your code expires in '.$expiresInMinutes.' minutes. Never share it with anyone.'"
    :message="$message ?? null"
>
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
</x-organization-mail>
