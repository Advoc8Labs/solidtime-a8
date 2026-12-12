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
     * Days between the earliest and the latest default date (-6 months to +12 months)
     */
    private const int DATE_RANGE_DAYS = 546;

    /**
     * Next default date, as an offset in days. Holidays are unique per organization and day, and the
     * faker's unique() only keeps date-times apart, not days, so the default dates are handed out in turn.
     */
    private static ?int $nextDayOffset = null;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => $this->nextDefaultDate(),
            'name' => $this->faker->words(2, true),
            'organization_id' => Organization::factory(),
        ];
    }

    private function nextDefaultDate(): string
    {
        self::$nextDayOffset ??= $this->faker->numberBetween(0, self::DATE_RANGE_DAYS - 1);
        $offset = self::$nextDayOffset;
        self::$nextDayOffset = ($offset + 1) % self::DATE_RANGE_DAYS;

        return Carbon::today()->subMonths(6)->addDays($offset)->toDateString();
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
