<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Utilization;

use App\Enums\EmploymentType;
use App\Models\Member;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use App\Service\Utilization\UtilizationTargetService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationTargetService::class)]
class UtilizationTargetServiceTest extends TestCaseWithDatabase
{
    private UtilizationTargetService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(UtilizationTargetService::class);
    }

    private function defaults(Organization $organization): void
    {
        UtilizationTargetDefault::factory()->forOrganization($organization)->forJobTitle('Senior Designer', 85)->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forDepartment('Creative', 75)->create();
        UtilizationTargetDefault::factory()->forOrganization($organization)->forEmploymentType(EmploymentType::Freelance, 60)->create();
    }

    public function test_targets_are_resolved_in_order_member_job_title_department_employment_type(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $this->defaults($organization);
        $own = Member::factory()->forOrganization($organization)->create([
            'utilization_target' => 50,
            'job_title' => 'Senior Designer',
            'department' => 'Creative',
            'employment_type' => EmploymentType::Freelance,
        ]);
        $byJobTitle = Member::factory()->forOrganization($organization)->create([
            'job_title' => 'Senior Designer',
            'department' => 'Creative',
            'employment_type' => EmploymentType::Freelance,
        ]);
        $byDepartment = Member::factory()->forOrganization($organization)->create([
            'job_title' => 'Producer',
            'department' => 'Creative',
            'employment_type' => EmploymentType::Freelance,
        ]);
        $byType = Member::factory()->forOrganization($organization)->create([
            'job_title' => 'Producer',
            'department' => 'Accounts',
            'employment_type' => EmploymentType::Freelance,
        ]);
        $none = Member::factory()->forOrganization($organization)->create([
            'job_title' => null,
            'department' => null,
            'employment_type' => EmploymentType::Fte,
        ]);

        // Act
        $targets = $this->service->targetsFor($organization, [$own, $byJobTitle, $byDepartment, $byType, $none]);

        // Assert
        $this->assertSame(50, $targets[$own->getKey()]->target);
        $this->assertSame('member', $targets[$own->getKey()]->source);
        $this->assertSame(85, $targets[$byJobTitle->getKey()]->target);
        $this->assertSame('job_title', $targets[$byJobTitle->getKey()]->source);
        $this->assertSame(75, $targets[$byDepartment->getKey()]->target);
        $this->assertSame('department', $targets[$byDepartment->getKey()]->source);
        $this->assertSame(60, $targets[$byType->getKey()]->target);
        $this->assertSame('employment_type', $targets[$byType->getKey()]->source);
        $this->assertNull($targets[$none->getKey()]->target);
        $this->assertNull($targets[$none->getKey()]->source);
    }

    public function test_matching_ignores_case_and_surrounding_whitespace(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $this->defaults($organization);
        $jobTitle = Member::factory()->forOrganization($organization)->create(['job_title' => '  senior DESIGNER ']);
        $department = Member::factory()->forOrganization($organization)->create(['job_title' => 'Junior', 'department' => 'CREATIVE']);

        // Act
        $targets = $this->service->targetsFor($organization, [$jobTitle, $department]);

        // Assert
        $this->assertSame(85, $targets[$jobTitle->getKey()]->target);
        $this->assertSame('job_title', $targets[$jobTitle->getKey()]->source);
        $this->assertSame(75, $targets[$department->getKey()]->target);
        $this->assertSame('department', $targets[$department->getKey()]->source);
    }

    public function test_a_member_target_of_zero_is_a_target(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $this->defaults($organization);
        $member = Member::factory()->forOrganization($organization)->create(['utilization_target' => 0, 'department' => 'Creative']);

        // Act
        $targets = $this->service->targetsFor($organization, [$member]);

        // Assert
        $this->assertSame(0, $targets[$member->getKey()]->target);
        $this->assertSame('member', $targets[$member->getKey()]->source);
    }

    public function test_defaults_of_other_organizations_are_ignored(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $this->defaults(Organization::factory()->create());
        $member = Member::factory()->forOrganization($organization)->create(['department' => 'Creative']);

        // Act
        $targets = $this->service->targetsFor($organization, [$member]);

        // Assert
        $this->assertNull($targets[$member->getKey()]->target);
    }

    public function test_targets_of_many_members_need_one_query(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $this->defaults($organization);
        $members = Member::factory()->forOrganization($organization)->count(5)->create(['department' => 'Creative']);

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $targets = $this->service->targetsFor($organization, $members);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertSame(1, $queries);
        $this->assertCount(5, $targets);
    }
}
