<?php

namespace App\Organization\Enums;

enum TeamFocusPhase: string
{
    case FOCUS = 'focus';
    case ACTIVITY = 'activity';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
}
