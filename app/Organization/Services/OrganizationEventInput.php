<?php

namespace App\Organization\Services;

use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\EventCategory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Validates and normalises the body of the event create and edit endpoints.
 *
 * The Organization Hub's original contract stays valid: title, description, location, meeting_url, starts_at,
 * ends_at and is_active, accepted exactly as before (any date the server can parse, read as UTC when it has no
 * timezone). category, format, capacity and status are optional additions. Every field that is sent is checked
 * strictly, and fields that are not sent get safe defaults on create.
 *
 * It runs inside the controller, after the permission check, as the Hub endpoints always did.
 */
final class OrganizationEventInput
{
    /** @return array<string, mixed> Values ready for the model, dates in UTC. */
    public static function forCreate(Request $request): array
    {
        $data = self::validate($request, create: true);

        $starts = self::utc($data['starts_at']);
        $location = self::clean($data['location'] ?? null);
        $meetingUrl = $data['meeting_url'] ?? null;

        return [
            'title' => trim($data['title']),
            'description' => self::clean($data['description'] ?? null),
            'location' => $location,
            'meeting_url' => $meetingUrl,
            'starts_at' => $starts,
            'ends_at' => isset($data['ends_at']) ? self::utc($data['ends_at']) : $starts->addHour(),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'format' => $data['format'] ?? self::guessFormat($location, $meetingUrl)->value,
            'category' => $data['category'] ?? EventCategory::OTHER->value,
            'capacity' => $data['capacity'] ?? null,
            'status' => $data['status'] ?? ActivityStatus::PUBLISHED->value,
        ];
    }

    /** @return array<string, mixed> Only the fields that were sent. */
    public static function forUpdate(Request $request): array
    {
        $data = self::validate($request, create: false);

        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = self::utc($data[$field]);
            }
        }

        return $data;
    }

    private static function validate(Request $request, bool $create): array
    {
        $required = $create ? ['required'] : ['sometimes', 'required'];

        $rules = [
            'title' => [...$required, 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url', 'max:2048'],
            'starts_at' => [...$required, 'date'],
            'ends_at' => $create ? ['nullable', 'date', 'after_or_equal:starts_at'] : ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'category' => ['sometimes', Rule::enum(EventCategory::class)],
            'format' => ['sometimes', Rule::enum(ActivityFormat::class)],
            'capacity' => ['sometimes', 'nullable', 'integer', 'between:1,10000'],
            'status' => ['sometimes', $create
                ? Rule::enum(ActivityStatus::class)->only([ActivityStatus::DRAFT, ActivityStatus::PUBLISHED])
                : Rule::enum(ActivityStatus::class)],
        ];

        $messages = [
            'status.Illuminate\Validation\Rules\Enum' => $create
                ? 'The status must be one of: draft, published.'
                : 'The status must be one of: draft, published, cancelled.',
        ];

        $validator = Validator::make($request->all(), $rules, $messages, [
            'ends_at' => 'end date',
            'meeting_url' => 'meeting link',
            'starts_at' => 'start date',
            'is_active' => 'active flag',
        ]);

        if ($create) {
            $validator->after(function ($validator) use ($request): void {
                // A status that is sent opts in to the stricter rules: the event must start in the future.
                if ($request->has('status') && ! $validator->errors()->has('starts_at') && is_string($request->input('starts_at'))
                    && self::utc($request->input('starts_at'))->lte(now())) {
                    $validator->errors()->add('starts_at', 'The start date must be in the future.');
                }

                // A format that is sent must come with the place it needs. A guessed format never asks for more than was sent.
                $format = ActivityFormat::tryFrom((string) $request->input('format'));
                $errors = $format
                    ? OrganizationActivityRules::errors($format, $request->input('location'), $request->input('meeting_url'), null, null, false)
                    : [];

                foreach ($errors as $field => $message) {
                    $validator->errors()->add($field, $message);
                }
            });
        }

        return $validator->validate();
    }

    private static function guessFormat(?string $location, ?string $meetingUrl): ActivityFormat
    {
        return match (true) {
            filled($location) && filled($meetingUrl) => ActivityFormat::HYBRID,
            filled($meetingUrl) => ActivityFormat::ONLINE,
            default => ActivityFormat::IN_PERSON,
        };
    }

    private static function clean(?string $value): ?string
    {
        return $value === null ? null : trim($value);
    }

    private static function utc(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC')->setTimezone('UTC')->startOfSecond();
    }
}
