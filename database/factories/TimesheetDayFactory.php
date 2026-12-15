<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TimesheetDayStatus;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimesheetDay;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<TimesheetDay>
 */
class TimesheetDayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'member_id' => fn (array $attributes) => Member::factory()->create(['organization_id' => $attributes['organization_id']])->getKey(),
            'date' => Carbon::now()->startOfWeek()->toDateString(),
            'status' => TimesheetDayStatus::Submitted,
            'tracked_seconds' => 8 * 3600,
            'submitted_at' => Carbon::now(),
        ];
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
        ]);
    }

    public function onDate(string $date): self
    {
        return $this->state(fn (array $attributes): array => [
            'date' => $date,
        ]);
    }

    public function approved(?Member $reviewer = null): self
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TimesheetDayStatus::Approved,
            'reviewed_at' => Carbon::now(),
            'reviewed_by_member_id' => $reviewer?->getKey(),
        ]);
    }

    /**
     * A8: the member asked to reopen the (approved) day
     */
    public function reopenRequested(?string $message = 'Forgot the client call'): self
    {
        return $this->state(fn (array $attributes): array => [
            'reopen_requested_at' => Carbon::now(),
            'reopen_request_message' => $message,
        ]);
    }

    public function returned(string $comment = 'Please fix', ?Member $reviewer = null): self
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TimesheetDayStatus::Returned,
            'reviewed_at' => Carbon::now(),
            'reviewed_by_member_id' => $reviewer?->getKey(),
            'comment' => $comment,
        ]);
    }
}
