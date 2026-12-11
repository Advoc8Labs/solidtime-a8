<?php

declare(strict_types=1);

namespace Tests\Unit\Model;

use App\Enums\ContractCapPeriod;
use App\Enums\EmploymentType;
use App\Enums\UtilizationTargetKind;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Models\UtilizationTargetDefault;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(UtilizationTargetDefault::class)]
#[CoversClass(Member::class)]
#[CoversClass(Project::class)]
#[CoversClass(Task::class)]
#[CoversClass(Organization::class)]
class UtilizationModelsTest extends ModelTestAbstract
{
    public function test_projects_and_tasks_are_not_internal_by_default(): void
    {
        // Act
        $project = Project::factory()->create();
        $task = Task::factory()->forProject($project)->create();
        $project->refresh();
        $task->refresh();

        // Assert
        $this->assertFalse($project->is_internal);
        $this->assertFalse($task->is_internal);
    }

    public function test_member_utilization_fields_are_cast(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'utilization_target' => 70,
            'contract_cap_seconds' => 80 * 3600,
            'contract_cap_period' => ContractCapPeriod::Month,
        ]);

        // Act
        $member->refresh();

        // Assert
        $this->assertSame(70, $member->utilization_target);
        $this->assertSame(80 * 3600, $member->contract_cap_seconds);
        $this->assertSame(ContractCapPeriod::Month, $member->contract_cap_period);
    }

    public function test_member_utilization_fields_default_to_null(): void
    {
        // Act
        $member = Member::factory()->create();
        $member->refresh();

        // Assert
        $this->assertNull($member->utilization_target);
        $this->assertNull($member->contract_cap_seconds);
        $this->assertNull($member->contract_cap_period);
    }

    public function test_organization_has_target_defaults_and_digest_is_off_by_default(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forJobTitle('Designer', 80)->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forEmploymentType(EmploymentType::Fte, 75)->create();

        // Act
        $organization->refresh();
        $defaults = $organization->utilizationTargetDefaults()->orderBy('target')->get();

        // Assert
        $this->assertFalse($organization->utilization_digest_enabled);
        $this->assertCount(2, $defaults);
        $this->assertSame(UtilizationTargetKind::EmploymentType, $defaults[0]->kind);
        $this->assertSame('fte', $defaults[0]->value);
        $this->assertSame(80, $defaults[1]->target);
    }

    public function test_a_default_value_is_unique_per_kind_ignoring_case(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forDepartment('Creative', 80)->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forJobTitle('creative', 70)->create();

        // Assert
        $this->expectException(QueryException::class);

        // Act
        UtilizationTargetDefault::factory()->forOrganization($organization)->forDepartment('creative', 60)->create();
    }
}
