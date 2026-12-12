<?php

namespace App\Organization\Enums;

enum TeamFocusDndMode: string
{
    case PENDING = 'pending';
    case AUTO_MOBILE = 'auto_mobile';
    case MANUAL_ACKNOWLEDGED = 'manual_acknowledged';
    case EXEMPT_URGENT_CONTACT = 'exempt_urgent_contact';
}
