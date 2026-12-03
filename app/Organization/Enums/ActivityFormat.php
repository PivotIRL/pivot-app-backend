<?php

namespace App\Organization\Enums;

enum ActivityFormat: string
{
    case IN_PERSON = 'in_person';
    case ONLINE = 'online';
    case HYBRID = 'hybrid';

    public function needsLocation(): bool
    {
        return $this !== self::ONLINE;
    }

    public function needsMeetingUrl(): bool
    {
        return $this !== self::IN_PERSON;
    }
}
