<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\LeaveKind;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<MemberLeave>
 */
class MemberLeaveFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = Carbon::instance($this->faker->dateTimeBetween('-1 month', '+3 months'))->startOfDay();

        return [
            'starts_on' => $start->toDateString(),
            'ends_on' => $start->copy()->addDays($this->faker->numberBetween(0, 9))->toDateString(),
            'kind' => $this->faker->randomElement(LeaveKind::cases()),
            'note' => null,
            'organization_id' => Organization::factory(),
            // The member has to belong to the organization of the leave
            'member_id' => fn (array $attributes) => Member::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
        ];
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
        ]);
    }

    public function between(Carbon $start, Carbon $end): self
    {
        return $this->state(fn (array $attributes): array => [
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
        ]);
    }
}
