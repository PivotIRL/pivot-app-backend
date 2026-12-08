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
