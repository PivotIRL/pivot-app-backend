<?php

namespace App\Organization\Enums;

enum TeamMemberRole: string
{
    case LEADER = 'leader';
    case MEMBER = 'member';

    public function label(): string
    {
        return match ($this) {
            self::LEADER => 'Team Leader',
            self::MEMBER => 'Member',
        };
    }
}
