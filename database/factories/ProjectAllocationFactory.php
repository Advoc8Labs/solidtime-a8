<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Project;
use App\Models\ProjectAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<ProjectAllocation>
 */
class ProjectAllocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            // Organization and member follow the project
            'organization_id' => fn (array $attributes) => Project::query()->findOrFail($attributes['project_id'])->organization_id,
            'member_id' => fn (array $attributes) => Member::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'role_label' => null,
            'is_tentative' => false,
            'note' => null,
            'sort_order' => 0,
        ];
    }

    public function forProject(Project $project): self
    {
        return $this->state(fn (array $attributes): array => [
            'project_id' => $project->getKey(),
            'organization_id' => $project->organization_id,
        ]);
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'member_id' => $member->getKey(),
            'role_label' => null,
        ]);
    }

    /**
     * Line for a role that is not assigned to a person yet.
     */
    public function roleOnly(string $roleLabel = 'Designer'): self
    {
        return $this->state(fn (array $attributes): array => [
            'member_id' => null,
            'role_label' => $roleLabel,
        ]);
    }

    public function tentative(): self
    {
        return $this->state(fn (array $attributes): array => [
            'is_tentative' => true,
        ]);
    }

    /**
     * Plan the same number of hours in each of the given consecutive weeks.
     */
    public function withWeeks(Carbon $firstWeek, int $weeks, int $secondsPerWeek): self
    {
        return $this->afterCreating(function (ProjectAllocation $allocation) use ($firstWeek, $weeks, $secondsPerWeek): void {
            $monday = $firstWeek->copy()->startOfWeek(Carbon::MONDAY);
            for ($i = 0; $i < $weeks; $i++) {
                AllocationWeek::factory()->create([
                    'allocation_id' => $allocation->getKey(),
                    'week_start' => $monday->copy()->addWeeks($i)->toDateString(),
                    'seconds' => $secondsPerWeek,
                ]);
            }
        });
    }
}
