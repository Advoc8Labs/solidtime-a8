<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Organization;
use App\Models\OrganizationHoliday;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<OrganizationHoliday>
 */
class OrganizationHolidayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => Carbon::instance($this->faker->unique()->dateTimeBetween('-6 months', '+12 months'))->toDateString(),
            'name' => $this->faker->words(2, true),
            'organization_id' => Organization::factory(),
        ];
    }

    public function forOrganization(Organization $organization): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $organization->getKey(),
        ]);
    }

    public function on(Carbon $date): self
    {
        return $this->state(fn (array $attributes): array => [
            'date' => $date->toDateString(),
        ]);
    }
}
