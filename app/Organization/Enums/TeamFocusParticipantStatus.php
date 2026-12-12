<?php

namespace App\Organization\Enums;

enum TeamFocusParticipantStatus: string
{
    case NOTIFIED = 'notified';
    case ACTIVE = 'active';
    case DISCONNECTED = 'disconnected';
    case LEFT = 'left';
    case COMPLETED = 'completed';
}
