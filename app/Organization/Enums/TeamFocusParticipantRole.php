<?php

namespace App\Organization\Enums;

enum TeamFocusParticipantRole: string
{
    case PARTICIPANT = 'participant';
    case URGENT_CONTACT = 'urgent_contact';

    public function badge(): ?string
    {
        return match ($this) {
            self::URGENT_CONTACT => 'Handling Urgent Matters',
            self::PARTICIPANT => null,
        };
    }
}
