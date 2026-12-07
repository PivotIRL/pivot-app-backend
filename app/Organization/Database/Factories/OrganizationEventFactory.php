<?php

namespace App\Organization\Database\Factories;

use App\Organization\Database\Factories\Concerns\HasActivityStates;
use App\Organization\Enums\EventCategory;
use App\Organization\Models\OrganizationEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationEvent>
 */
class OrganizationEventFactory extends Factory
{
    use HasActivityStates;

    protected $model = OrganizationEvent::class;

    public function definition(): array
    {
        return [
            ...$this->activityDefinition(),
            'title' => 'Wellbeing talk',
            'category' => EventCategory::WELLBEING,
            'capacity' => null,
            'is_active' => true,
        ];
    }
}
