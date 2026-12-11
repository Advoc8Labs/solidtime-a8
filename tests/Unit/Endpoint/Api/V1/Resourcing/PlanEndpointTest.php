<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\EmploymentType;
use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\PlanController;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(PlanController::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(WeekService::class)]
class PlanEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function projectWithWindow(Organization $organization, string $startsOn = '2026-12-07', string $endsOn = '2026-12-27'): Project
    {
        return Project::factory()->forOrganization($organization)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'plan_status' => PlanStatus::Approved,
        ]);
    }

    private function memberOf(Organization $organization, array $attributes = []): Member
    {
        return Member::factory()->forOrganization($organization)->create($attributes);
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function planningRoles(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
            'manager' => [Role::Manager],
        ];
    }

    public function test_show_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_fails_if_the_project_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all']);
        $otherProject = $this->projectWithWindow(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $otherProject->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    #[DataProvider('planningRoles')]
    public function test_show_returns_all_lines_with_money_fields_for_planning_roles(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $project = $this->projectWithWindow($data->organization);
        $alice = $this->memberOf($data->organization, ['cost_rate' => 5000]);
        $bob = $this->memberOf($data->organization);
        ProjectAllocation::factory()->forProject($project)->forMember($alice)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 10 * self::HOUR)->create(['sort_order' => 0]);
        ProjectAllocation::factory()->forProject($project)->forMember($bob)->create(['sort_order' => 1]);
        ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')->create(['sort_order' => 2]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.project.id', $project->getKey());
        $response->assertJsonPath('data.project.starts_on', '2026-12-07');
        $response->assertJsonPath('data.project.plan_status', 'approved');
        $response->assertJsonPath('data.weeks', ['2026-12-07', '2026-12-14', '2026-12-21']);
        $response->assertJsonCount(3, 'data.lines');
        $response->assertJsonPath('data.lines.0.member_id', $alice->getKey());
        $response->assertJsonPath('data.lines.0.total_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.lines.0.weeks.0', ['week_start' => '2026-12-07', 'seconds' => 10 * self::HOUR]);
        $response->assertJsonPath('data.lines.0.cost_rate', 5000);
        $response->assertJsonPath('data.lines.0.total_cost', 100000);
        $response->assertJsonPath('data.lines.2.member_id', null);
        $response->assertJsonPath('data.lines.2.role_label', 'Designer');
        $response->assertJsonPath('data.totals.planned_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.totals.planned_cost', 100000);
        $response->assertJsonCount(2, 'data.members');
        $response->assertJsonCount(2, 'data.actuals');
        $response->assertJsonPath('data.latest_version', null);
    }

    public function test_show_for_employee_returns_only_their_own_line_without_money_fields(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        $other = $this->memberOf($data->organization, ['cost_rate' => 5000]);
        $data->member->cost_rate = 4000;
        $data->member->save();
        ProjectMember::factory()->forProject($project)->forMember($data->member)->create();
        $ownLine = ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($other)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->roleOnly()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.id', $ownLine->getKey());
        $response->assertJsonMissingPath('data.lines.0.cost_rate');
        $response->assertJsonMissingPath('data.lines.0.bill_rate');
        $response->assertJsonMissingPath('data.lines.0.total_cost');
        $response->assertJsonMissingPath('data.lines.0.total_billable');
        $response->assertJsonMissingPath('data.totals.planned_cost');
        $response->assertJsonMissingPath('data.totals.planned_billable');
        $response->assertJsonCount(1, 'data.members');
        $response->assertJsonPath('data.members.0.member_id', $data->member->getKey());
    }

    public function test_show_fails_for_employee_if_the_project_is_not_visible_to_them(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_hides_money_fields_for_a_role_that_can_plan_but_not_see_costs(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'resourcing:plan']);
        $project = $this->projectWithWindow($data->organization);
        $member = $this->memberOf($data->organization, ['cost_rate' => 5000]);
        ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonMissingPath('data.lines.0.cost_rate');
        $response->assertJsonMissingPath('data.totals.planned_cost');
    }

    public function test_show_returns_capacity_and_load_of_planned_members_per_visible_week(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $estimateProject = Project::factory()->forOrganization($data->organization)->create(['plan_status' => PlanStatus::Estimate]);
        $member = $this->memberOf($data->organization, ['employment_type' => EmploymentType::Fte]);
        ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 30 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($estimateProject)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 5 * self::HOUR)->create();
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-17'), Carbon::parse('2026-12-18'))
            ->create();
        // Tracked time on a project without a line for the member counts as unplanned load
        TimeEntry::factory()->forMember($member)->startWithDuration(Carbon::parse('2026-12-15 08:00:00', 'UTC'), 2 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.members.0.member_id', $member->getKey());
        $response->assertJsonPath('data.members.0.weeks.2026-12-07.capacity_seconds', 40 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-07.firm_seconds', 30 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-14.capacity_seconds', 24 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-14.leave_days', 2);
        $response->assertJsonPath('data.members.0.weeks.2026-12-14.firm_seconds', 30 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-14.tentative_seconds', 5 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-14.unplanned_actual_seconds', 2 * self::HOUR);
        $response->assertJsonPath('data.members.0.weeks.2026-12-21.firm_seconds', 0);
    }

    public function test_show_returns_actual_seconds_per_line_grouped_by_iso_week_in_the_timezone_of_the_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $viennaUser = User::factory()->create(['timezone' => 'Europe/Vienna']);
        $member = Member::factory()->forOrganization($data->organization)->forUser($viennaUser)->create();
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
        // Sunday 23:30 UTC is monday 00:30 in Vienna
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-13 23:30:00', 'UTC'), self::HOUR)->create();
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-08 09:00:00', 'UTC'), 2 * self::HOUR)->create();
        // Time on other projects and breaks do not count
        TimeEntry::factory()->forMember($member)
            ->startWithDuration(Carbon::parse('2026-12-08 12:00:00', 'UTC'), self::HOUR)->create();
        TimeEntry::factory()->forMember($member)->isBreak()
            ->startWithDuration(Carbon::parse('2026-12-08 13:00:00', 'UTC'), self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.actuals.0.allocation_id', $line->getKey());
        $response->assertJsonPath('data.actuals.0.weeks', ['2026-12-07' => 2 * self::HOUR, '2026-12-14' => self::HOUR]);
        $response->assertJsonPath('data.actuals.0.total_seconds', 3 * self::HOUR);
    }

    public function test_show_uses_the_requested_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [
            $data->organization->getKey(),
            $project->getKey(),
            'from' => '2026-12-30',
            'to' => '2027-01-12',
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.weeks', ['2026-12-28', '2027-01-04', '2027-01-11']);
    }

    public function test_show_fails_if_too_many_weeks_are_requested(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [
            $data->organization->getKey(),
            $project->getKey(),
            'from' => '2026-01-05',
            'to' => '2028-12-31',
        ]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['to']);
    }

    public function test_show_returns_the_latest_version_summary(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        PlanVersion::factory()->forProject($project)->create();
        PlanVersion::factory()->forProject($project)->change(1)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.latest_version.number', 1);
        $response->assertJsonPath('data.latest_version.kind', 'change');
    }

    public function test_show_needs_the_same_number_of_queries_for_many_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $smallProject = $this->projectWithWindow($data->organization);
        $bigProject = $this->projectWithWindow($data->organization);
        $createLine = function (Project $project): void {
            $member = $this->memberOf($project->organization);
            MemberLeave::factory()->forMember($member)
                ->between(Carbon::parse('2026-12-08'), Carbon::parse('2026-12-08'))
                ->create();
            ProjectAllocation::factory()->forProject($project)->forMember($member)
                ->withWeeks(Carbon::parse('2026-12-07'), 3, 5 * self::HOUR)->create();
            TimeEntry::factory()->forMember($member)->forProject($project)
                ->startWithDuration(Carbon::parse('2026-12-08 09:00:00', 'UTC'), self::HOUR)->create();
        };
        $createLine($smallProject);
        for ($i = 0; $i < 8; $i++) {
            $createLine($bigProject);
        }
        ProjectAllocation::factory()->forProject($bigProject)->roleOnly()->create();
        Passport::actingAs($data->user);
        // Warm up caches of the first request (permissions, membership)
        $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $smallProject->getKey()]));

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $smallProject->getKey()]));
        $smallQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $bigResponse = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $bigProject->getKey()]));
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $bigResponse->assertJsonCount(9, 'data.lines');
        $this->assertSame($smallQueries, $bigQueries);
    }

    public function test_update_sets_the_plan_window_and_status(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = Project::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.update', [$data->organization->getKey(), $project->getKey()]), [
            'starts_on' => '2027-01-04',
            'ends_on' => '2027-02-26',
            'plan_status' => 'estimate',
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.starts_on', '2027-01-04');
        $response->assertJsonPath('data.ends_on', '2027-02-26');
        $response->assertJsonPath('data.plan_status', 'estimate');
        $project->refresh();
        $this->assertSame('2027-01-04', $project->starts_on?->toDateString());
        $this->assertSame(PlanStatus::Estimate, $project->plan_status);
    }

    public function test_update_fails_if_the_end_is_before_the_start(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.update', [$data->organization->getKey(), $project->getKey()]), [
            'ends_on' => '2026-12-01',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['ends_on']);
    }

    public function test_update_can_not_change_the_status_of_an_approved_plan(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.update', [$data->organization->getKey(), $project->getKey()]), [
            'plan_status' => 'estimate',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan_status']);
        $this->assertSame(PlanStatus::Approved, $project->refresh()->plan_status);
    }

    public function test_update_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.update', [$data->organization->getKey(), $project->getKey()]), [
            'starts_on' => '2027-01-04',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_cells_batch_upsert_is_idempotent_and_returns_the_changed_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 4 * self::HOUR)->create();
        $untouched = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 4 * self::HOUR)->create();
        Passport::actingAs($data->user);
        $body = [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => 6 * self::HOUR],
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-14', 'seconds' => 3 * self::HOUR],
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-21', 'seconds' => 0],
            ],
        ];
        $url = route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]);

        // Act
        $firstResponse = $this->putJson($url, $body);
        $secondResponse = $this->putJson($url, $body);

        // Assert
        $this->assertResponseCode($firstResponse, 200);
        $this->assertResponseCode($secondResponse, 200);
        $this->assertSame($firstResponse->json('data.0.weeks'), $secondResponse->json('data.0.weeks'));
        $secondResponse->assertJsonCount(1, 'data');
        $secondResponse->assertJsonPath('data.0.id', $line->getKey());
        $secondResponse->assertJsonPath('data.0.total_seconds', 9 * self::HOUR);
        $this->assertSame(2, AllocationWeek::query()->where('allocation_id', $line->getKey())->count());
        $this->assertSame(4 * self::HOUR, (int) AllocationWeek::query()->where('allocation_id', $untouched->getKey())->sum('seconds'));
    }

    public function test_cells_with_zero_seconds_delete_the_row(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 4 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]), [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => 0],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertDatabaseMissing(AllocationWeek::class, ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07']);
        $this->assertSame(1, AllocationWeek::query()->where('allocation_id', $line->getKey())->count());
        $response->assertJsonPath('data.0.total_seconds', 4 * self::HOUR);
    }

    public function test_cells_last_value_of_the_same_cell_wins(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]), [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => self::HOUR],
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => 2 * self::HOUR],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.total_seconds', 2 * self::HOUR);
    }

    public function test_cells_fail_for_a_line_of_another_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $otherLine = ProjectAllocation::factory()->forProject($this->projectWithWindow($data->organization))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]), [
            'cells' => [
                ['allocation_id' => $otherLine->getKey(), 'week_start' => '2026-12-07', 'seconds' => self::HOUR],
            ],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['cells']);
        $this->assertSame(0, AllocationWeek::query()->count());
    }

    public function test_cells_fail_if_the_week_does_not_start_on_a_monday(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]), [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-08', 'seconds' => self::HOUR],
            ],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['cells.0.week_start']);
    }

    public function test_cells_fail_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $project->getKey()]), [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => self::HOUR],
            ],
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_cells_fail_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->projectWithWindow(Organization::factory()->create());
        $line = ProjectAllocation::factory()->forProject($otherProject)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.cells', [$data->organization->getKey(), $otherProject->getKey()]), [
            'cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => self::HOUR],
            ],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, AllocationWeek::query()->count());
    }

    public function test_shift_moves_every_line_and_the_project_window_and_keeps_the_totals(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $first = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 3, 5 * self::HOUR)->create(['sort_order' => 0]);
        $second = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 7 * self::HOUR)->create(['sort_order' => 1]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.shift', [$data->organization->getKey(), $project->getKey()]), [
            'weeks' => 2,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('project.starts_on', '2026-12-21');
        $response->assertJsonPath('project.ends_on', '2027-01-10');
        $response->assertJsonPath('data.0.id', $first->getKey());
        $response->assertJsonPath('data.0.total_seconds', 15 * self::HOUR);
        $response->assertJsonPath('data.0.weeks.0.week_start', '2026-12-21');
        $response->assertJsonPath('data.1.id', $second->getKey());
        $response->assertJsonPath('data.1.weeks', [['week_start' => '2026-12-28', 'seconds' => 7 * self::HOUR]]);
    }

    public function test_shift_fails_for_zero_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.shift', [$data->organization->getKey(), $project->getKey()]), [
            'weeks' => 0,
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['weeks']);
    }
}
