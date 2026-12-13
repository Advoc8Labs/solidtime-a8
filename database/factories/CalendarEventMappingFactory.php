<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CalendarEventMapping;
use App\Models\Member;
use App\Models\Project;
use App\Service\TimeSuggestions\CalendarEventSignature;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<CalendarEventMapping>
 */
class CalendarEventMappingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $signature = CalendarEventSignature::fromEvent($this->faker->words(3, true), []);

        return [
            'project_id' => Project::factory(),
            'organization_id' => fn (array $attributes) => Project::query()->findOrFail($attributes['project_id'])->organization_id,
            'member_id' => fn (array $attributes) => Member::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'task_id' => null,
            'title_hash' => $signature->titleHash(),
            'title_tokens' => $signature->titleTokens,
            'attendees_hash' => $signature->attendeesHash,
            'use_count' => 1,
            'last_used_at' => Carbon::now(),
        ];
    }

    /**
     * @param  list<string>  $attendees
     */
    public function forEvent(string $title, array $attendees = []): self
    {
        $signature = CalendarEventSignature::fromEvent($title, $attendees);

        return $this->state(fn (array $attributes): array => [
            'title_hash' => $signature->titleHash(),
            'title_tokens' => $signature->titleTokens,
            'attendees_hash' => $signature->attendeesHash,
        ]);
    }
}
