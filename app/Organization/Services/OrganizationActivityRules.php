<?php

namespace App\Organization\Services;

use App\Organization\Enums\ActivityFormat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Rules that depend on more than one field. Create checks the submitted values; edit checks the record
 * as it will be after the change.
 */
final class OrganizationActivityRules
{
    /** ISO 8601 with an explicit timezone ("Z" or an offset), with or without fractional seconds. */
    public const DATE_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** Converts a validated date to the application timezone (UTC), at the precision the database keeps. */
    public static function toUtc(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->setTimezone(config('app.timezone'))->startOfSecond();
    }

    /**
     * Null values are skipped: whether a field is required or well formed is the request's job.
     *
     * @return array<string, string> Error message per field.
     */
    public static function errors(
        ?ActivityFormat $format,
        mixed $location,
        mixed $meetingUrl,
        ?CarbonInterface $startsAt,
        ?CarbonInterface $endsAt,
        bool $mustStartInFuture,
    ): array {
        $errors = [];

        if ($format?->needsLocation() && blank($location)) {
            $errors['location'] = 'A location is required for in person and hybrid sessions.';
        }

        if ($format?->needsMeetingUrl() && blank($meetingUrl)) {
            $errors['meeting_url'] = 'A meeting link is required for online and hybrid sessions.';
        }

        if ($mustStartInFuture && $startsAt?->lte(now())) {
            $errors['starts_at'] = 'The start date must be in the future.';
        }

        if ($startsAt && $endsAt?->lte($startsAt)) {
            $errors['ends_at'] = 'The end date must be after the start date.';
        }

        return $errors;
    }
}
