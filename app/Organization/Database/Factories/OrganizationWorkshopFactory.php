<?php

namespace App\Organization\Database\Factories;

use App\Organization\Database\Factories\Concerns\HasActivityStates;
use App\Organization\Models\OrganizationWorkshop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationWorkshop>
 */
class OrganizationWorkshopFactory extends Factory
{
    use HasActivityStates;

    protected $model = OrganizationWorkshop::class;

    public function definition(): array
    {
        return [
            ...$this->activityDefinition(),
            'title' => 'Managing stress at work',
            'facilitator_name' => fake()->name(),
            'capacity' => 20,
        ];
    }
}
