<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Member;
use App\Models\Organization;
use App\Models\PinnedProject;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PinnedProject>
 */
class PinnedProjectFactory extends Factory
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
            // Member and project have to belong to the organization of the pin
            'member_id' => fn (array $attributes) => Member::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'project_id' => fn (array $attributes) => Project::factory()->state([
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

    public function forProject(Project $project, ?Task $task = null): self
    {
        return $this->state(fn (array $attributes): array => [
            'project_id' => $project->getKey(),
            'task_id' => $task?->getKey(),
        ]);
    }
}
