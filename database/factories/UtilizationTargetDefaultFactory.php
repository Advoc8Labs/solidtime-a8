<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\EmploymentType;
use App\Enums\UtilizationTargetKind;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UtilizationTargetDefault>
 */
class UtilizationTargetDefaultFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => UtilizationTargetKind::Department,
            'value' => $this->faker->unique()->word(),
            'target' => $this->faker->numberBetween(50, 90),
            'organization_id' => Organization::factory(),
        ];
    }

    public function forOrganization(Organization $organization): self
    {
        return $this->state(fn (array $attributes): array => [
            'organization_id' => $organization->getKey(),
        ]);
    }

    public function forJobTitle(string $jobTitle, int $target): self
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => UtilizationTargetKind::JobTitle,
            'value' => $jobTitle,
            'target' => $target,
        ]);
    }

    public function forDepartment(string $department, int $target): self
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => UtilizationTargetKind::Department,
            'value' => $department,
            'target' => $target,
        ]);
    }

    public function forEmploymentType(EmploymentType $type, int $target): self
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => UtilizationTargetKind::EmploymentType,
            'value' => $type->value,
            'target' => $target,
        ]);
    }
}
