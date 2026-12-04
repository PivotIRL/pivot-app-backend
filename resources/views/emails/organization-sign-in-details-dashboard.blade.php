<x-organization-mail
    title="Your dashboard sign-in details"
    preheader="Your email and password for the Pivot for Organizations dashboard. Keep them private."
    :message="$message ?? null"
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
