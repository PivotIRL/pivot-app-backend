<?php

namespace App\Organization\Enums;

enum TeamFocusSessionStatus: string
{
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
}
