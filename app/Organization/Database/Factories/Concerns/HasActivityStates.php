<?php

namespace App\Organization\Database\Factories\Concerns;

use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Models\Organization;

/**
 * Defaults and states shared by the event and workshop factories: an upcoming, in-person draft.
 */
trait HasActivityStates
{
    protected function activityDefinition(): array
    {
        $startsAt = now()->addWeek()->startOfHour();

        return [
            'organization_id' => Organization::factory(),
            'description' => fake()->sentence(),
            'format' => ActivityFormat::IN_PERSON,
            'location' => 'Main office',
            'meeting_url' => null,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'status' => ActivityStatus::DRAFT,
        ];
    }

    public function published(): static
    {
        return $this->state(['status' => ActivityStatus::PUBLISHED]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => ActivityStatus::CANCELLED]);
    }

    public function online(): static
    {
        return $this->state([
            'format' => ActivityFormat::ONLINE,
            'location' => null,
            'meeting_url' => 'https://meet.example.com/session',
        ]);
    }

    public function past(): static
    {
        return $this->state([
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHour(),
        ]);
    }
}
