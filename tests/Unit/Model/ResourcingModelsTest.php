<?php

declare(strict_types=1);

namespace Tests\Unit\Model;

use App\Enums\ClientSignoff;
use App\Enums\EmploymentType;
use App\Enums\LeaveKind;
use App\Enums\PlanStatus;
use App\Enums\PlanVersionKind;
use App\Enums\Weekday;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MemberLeave::class)]
#[CoversClass(OrganizationHoliday::class)]
#[CoversClass(ProjectAllocation::class)]
#[CoversClass(AllocationWeek::class)]
#[CoversClass(PlanVersion::class)]
#[CoversClass(Member::class)]
#[CoversClass(Project::class)]
class ResourcingModelsTest extends ModelTestAbstract
{
    public function test_member_has_resourcing_defaults(): void
    {
        // Act
        $member = Member::factory()->create();
        $member->refresh();

        // Assert
        $this->assertSame(EmploymentType::Fte, $member->employment_type);
        $this->assertNull($member->weekly_capacity);
        $this->assertSame(Member::DEFAULT_WEEKLY_CAPACITY, $member->effectiveWeeklyCapacity());
        $this->assertSame(
            [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday],
            $member->effectiveWorkingDays()
        );
    }

    public function test_member_resourcing_fields_are_cast(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'employment_type' => EmploymentType::Freelance,
            'job_title' => 'Video Editor',
            'weekly_capacity' => 30 * 3600,
            'working_days' => [Weekday::Monday->value, Weekday::Wednesday->value],
            'cost_rate' => 8000,
            'available_from' => '2026-11-01',
            'available_until' => '2027-03-31',
        ]);

        // Act
        $member->refresh();

        // Assert
        $this->assertSame(EmploymentType::Freelance, $member->employment_type);
        $this->assertSame(30 * 3600, $member->effectiveWeeklyCapacity());
        $this->assertSame([Weekday::Monday, Weekday::Wednesday], $member->effectiveWorkingDays());
        $this->assertSame(8000, $member->cost_rate);
        $this->assertSame('2027-03-31', $member->available_until?->toDateString());
    }

    public function test_leave_belongs_to_member_and_overlapping_scope_finds_it(): void
    {
        // Arrange
        $member = Member::factory()->create();
        $leave = MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-21'), Carbon::parse('2027-01-01'))
            ->create(['kind' => LeaveKind::Holiday]);

        // Act
        $inside = MemberLeave::query()->overlapping(Carbon::parse('2026-12-28'), Carbon::parse('2027-01-03'))->get();
        $outside = MemberLeave::query()->overlapping(Carbon::parse('2027-01-02'), Carbon::parse('2027-01-08'))->get();

        // Assert
        $this->assertTrue($member->leaves()->first()?->is($leave));
        $this->assertTrue($leave->organization->is($member->organization));
        $this->assertCount(1, $inside);
        $this->assertCount(0, $outside);
    }

    public function test_organization_has_holidays_and_dates_are_unique(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();

        // Assert
        $this->assertCount(1, $organization->holidays);
        $this->expectException(QueryException::class);

        // Act
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
    }

    public function test_project_has_plan_defaults(): void
    {
        // Act
        $project = Project::factory()->create();
        $project->refresh();

        // Assert
        $this->assertSame(PlanStatus::None, $project->plan_status);
        $this->assertNull($project->starts_on);
        $this->assertNull($project->approved_at);
    }

    public function test_allocation_belongs_to_project_and_member_and_has_weeks(): void
    {
        // Arrange
        $project = Project::factory()->create();
        $member = Member::factory()->forOrganization($project->organization)->create();
        $allocation = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-09'), 3, 10 * 3600)
            ->create();

        // Act
        $allocation->refresh();

        // Assert
        $this->assertTrue($allocation->project->is($project));
        $this->assertTrue($allocation->member?->is($member));
        $this->assertFalse($allocation->isRoleOnly());
        $this->assertCount(3, $allocation->weeks);
        $this->assertSame('2026-12-07', $allocation->weeks->first()?->week_start->toDateString());
        $this->assertSame(30 * 3600, (int) $allocation->weeks->sum('seconds'));
        $this->assertTrue($project->allocations->contains($allocation));
        $this->assertTrue($member->allocations->contains($allocation));
    }

    public function test_role_only_allocation_has_no_member(): void
    {
        // Act
        $allocation = ProjectAllocation::factory()->roleOnly('Designer')->create();
        $allocation->refresh();

        // Assert
        $this->assertTrue($allocation->isRoleOnly());
        $this->assertNull($allocation->member);
        $this->assertSame('Designer', $allocation->role_label);
    }

    public function test_allocation_needs_a_member_or_a_role(): void
    {
        // Assert
        $this->expectException(QueryException::class);

        // Act
        ProjectAllocation::factory()->create(['member_id' => null, 'role_label' => null]);
    }

    public function test_a_member_has_only_one_line_per_project(): void
    {
        // Arrange
        $project = Project::factory()->create();
        $member = Member::factory()->forOrganization($project->organization)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($member)->create();

        // Assert
        $this->expectException(QueryException::class);

        // Act
        ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
    }

    public function test_a_project_can_have_several_role_lines(): void
    {
        // Arrange
        $project = Project::factory()->create();

        // Act
        ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')->create();
        ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')->create();

        // Assert
        $this->assertSame(2, $project->allocations()->count());
    }

    public function test_allocation_week_must_start_on_a_monday(): void
    {
        // Arrange
        $allocation = ProjectAllocation::factory()->create();

        // Assert
        $this->expectException(QueryException::class);

        // Act
        AllocationWeek::factory()->create([
            'allocation_id' => $allocation->getKey(),
            'week_start' => '2026-12-09',
        ]);
    }

    public function test_deleting_a_project_deletes_its_plan(): void
    {
        // Arrange
        $allocation = ProjectAllocation::factory()->withWeeks(Carbon::parse('2026-12-07'), 2, 3600)->create();
        $project = $allocation->project;
        PlanVersion::factory()->forProject($project)->create();

        // Act
        $project->delete();

        // Assert
        $this->assertSame(0, ProjectAllocation::query()->count());
        $this->assertSame(0, AllocationWeek::query()->count());
        $this->assertSame(0, PlanVersion::query()->count());
    }

    public function test_plan_version_casts_and_numbers_are_unique_per_project(): void
    {
        // Arrange
        $project = Project::factory()->create();
        $member = Member::factory()->forOrganization($project->organization)->create();
        $baseline = PlanVersion::factory()->forProject($project)->create([
            'snapshot' => [['id' => 'a', 'member_id' => null, 'role_label' => 'Designer', 'is_tentative' => false, 'note' => null, 'sort_order' => 0, 'weeks' => ['2026-12-07' => 3600]]],
            'total_seconds' => 3600,
            'created_by_member_id' => $member->getKey(),
        ]);
        $change = PlanVersion::factory()->forProject($project)->change(1)->create(['client_signoff' => ClientSignoff::Pending]);

        // Act
        $baseline->refresh();
        $change->refresh();

        // Assert
        $this->assertSame(PlanVersionKind::Baseline, $baseline->kind);
        $this->assertSame(PlanVersionKind::Change, $change->kind);
        $this->assertSame(ClientSignoff::Pending, $change->client_signoff);
        $this->assertSame(3600, $baseline->snapshot[0]['weeks']['2026-12-07']);
        $this->assertTrue($baseline->createdBy?->is($member));
        $this->assertCount(2, $project->planVersions);
        $this->expectException(QueryException::class);
        PlanVersion::factory()->forProject($project)->change(1)->create();
    }
}
