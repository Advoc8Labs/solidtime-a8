<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ClientSignoff;
use App\Enums\PlanVersionKind;
use App\Models\PlanVersion;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanVersion>
 */
class PlanVersionFactory extends Factory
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
            'organization_id' => fn (array $attributes) => Project::query()->findOrFail($attributes['project_id'])->organization_id,
            'number' => 0,
            'kind' => PlanVersionKind::Baseline,
            'reason' => null,
            'client_signoff' => ClientSignoff::NotNeeded,
            'snapshot' => [],
            'total_seconds' => 0,
            'total_billable' => null,
            'total_cost' => null,
            'created_by_member_id' => null,
        ];
    }

    public function forProject(Project $project): self
    {
        return $this->state(fn (array $attributes): array => [
            'project_id' => $project->getKey(),
            'organization_id' => $project->organization_id,
        ]);
    }

    public function change(int $number, string $reason = 'Client asked for more edits'): self
    {
        return $this->state(fn (array $attributes): array => [
            'number' => $number,
            'kind' => PlanVersionKind::Change,
            'reason' => $reason,
        ]);
    }
}
