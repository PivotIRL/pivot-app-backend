<?php

namespace App\Organization\Enums;

enum EventCategory: string
{
    case WELLBEING = 'wellbeing';
    case SOCIAL = 'social';
    case LEARNING = 'learning';
    case TOWN_HALL = 'town_hall';
    case OTHER = 'other';
}
