<?php

namespace App\Organization\Enums;

/**
 * The "when" list filter. Upcoming records end in the future, including those running now.
 */
enum ActivityTimeframe: string
{
    case UPCOMING = 'upcoming';
    case PAST = 'past';
}
