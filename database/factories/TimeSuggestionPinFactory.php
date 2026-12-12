<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Member;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeSuggestionPin;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TimeSuggestionPin>
 */
class TimeSuggestionPinFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'organization_id' => fn (array $attributes) => Project::query()->findOrFail($attributes['project_id'])->organization_id,
            'member_id' => fn (array $attributes) => Member::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'task_id' => null,
        ];
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'member_id' => $member->getKey(),
            'organization_id' => $member->organization_id,
        ]);
    }

    public function forProject(Project $project, ?Task $task = null): self
    {
        return $this->state(fn (array $attributes): array => [
            'project_id' => $project->getKey(),
            'task_id' => $task?->getKey(),
        ]);
    }
}
