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
