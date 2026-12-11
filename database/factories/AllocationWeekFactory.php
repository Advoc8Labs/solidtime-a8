<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AllocationWeek;
use App\Models\ProjectAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<AllocationWeek>
 */
class AllocationWeekFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'allocation_id' => ProjectAllocation::factory(),
            'week_start' => Carbon::now()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'seconds' => $this->faker->numberBetween(1, 40) * 3600,
        ];
    }
}
