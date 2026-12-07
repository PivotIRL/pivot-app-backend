<?php

namespace App\Organization\Enums;

/**
 * Publication status of an organization event or workshop. Members only see published records.
 */
enum ActivityStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case CANCELLED = 'cancelled';

    /**
     * A draft can be published or cancelled, a published record can only be cancelled, and cancelled is final.
     * Keeping the current status is always allowed.
     */
    public function canChangeTo(self $next): bool
    {
        return $this === $next || match ($this) {
            self::DRAFT => true,
            self::PUBLISHED => $next === self::CANCELLED,
            self::CANCELLED => false,
        };
    }
}
