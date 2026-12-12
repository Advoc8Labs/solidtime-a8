<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\PlanTrackingController;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\PlanTrackingService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(PlanTrackingController::class)]
#[UsesClass(PlanTrackingService::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(WeekService::class)]
class PlanTrackingEndpointTest extends ApiEndpointTestAbstract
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

    private function projectWithWindow(Organization $organization, array $attributes = []): Project
    {
        return Project::factory()->forOrganization($organization)->create([
            'starts_on' => '2026-12-07',
            'ends_on' => '2026-12-27',
            'plan_status' => PlanStatus::Approved,
            ...$attributes,
        ]);
    }

    private function plannedMember(Project $project, array $attributes = []): array
    {
        $member = Member::factory()->forOrganization($project->organization)->create($attributes);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 3, 10 * self::HOUR)->create();
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-08 09:00:00', 'UTC'), 10 * self::HOUR)->create();

        return [$member, $line];
    }

    private function url(Organization $organization, Project $project, ?string $compare = null): string
    {
        $parameters = [$organization->getKey(), $project->getKey()];
        if ($compare !== null) {
            $parameters['compare'] = $compare;
        }

        return route('api.v1.resourcing.plan.tracking', $parameters);
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function rolesThatCanViewAll(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
            'manager' => [Role::Manager],
        ];
    }

    public function test_tracking_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project));

        // Assert
        $response->assertForbidden();
    }

    public function test_tracking_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization, ['is_public' => true]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project));

        // Assert
        $response->assertForbidden();
    }

    public function test_tracking_fails_if_the_project_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'resourcing:view-costs']);
        $otherProject = $this->projectWithWindow(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $otherProject));

        // Assert
        $response->assertForbidden();
    }

    #[DataProvider('rolesThatCanViewAll')]
    public function test_tracking_returns_kpis_status_series_people_and_money_for_roles_that_can_view_all(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $project = $this->projectWithWindow($data->organization, ['is_billable' => true, 'billable_rate' => 10000]);
        [$member, $line] = $this->plannedMember($project, ['cost_rate' => 5000]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.project.id', $project->getKey());
        $response->assertJsonPath('data.compare', 'latest');
        $response->assertJsonPath('data.compared_to', 'live');
        $response->assertJsonPath('data.version', null);
        $response->assertJsonPath('data.has_baseline', false);
        $response->assertJsonPath('data.current_week', '2026-12-14');
        $response->assertJsonPath('data.status', 'behind');
        $response->assertJsonPath('data.sentence', 'Behind: 10h logged of 20h planned to date');
        $response->assertJsonPath('data.kpis', [
            'plan_to_date_seconds' => 20 * self::HOUR,
            'actual_to_date_seconds' => 10 * self::HOUR,
            'total_plan_seconds' => 30 * self::HOUR,
            'remaining_seconds' => 20 * self::HOUR,
            'projected_finish_seconds' => 20 * self::HOUR,
        ]);
        $response->assertJsonPath('data.attention', []);
        $response->assertJsonCount(3, 'data.weeks');
        $response->assertJsonPath('data.weeks.0', ['week_start' => '2026-12-07', 'planned_seconds' => 10 * self::HOUR, 'actual_seconds' => 10 * self::HOUR]);
        $response->assertJsonPath('data.people.0.allocation_id', $line->getKey());
        $response->assertJsonPath('data.people.0.member_id', $member->getKey());
        $response->assertJsonPath('data.people.0.planned_total', 30 * self::HOUR);
        $response->assertJsonPath('data.people.0.variance', -10 * self::HOUR);
        $response->assertJsonPath('data.people.0.status', 'behind');
        $response->assertJsonPath('data.people.0.planned_cost', 150000);
        $response->assertJsonPath('data.people.0.actual_billable', 100000);
        $response->assertJsonPath('data.money', [
            'planned_billable' => 300000,
            'actual_billable' => 100000,
            'planned_cost' => 150000,
            'actual_cost' => 50000,
            'margin' => 50000,
            'planned_margin' => 150000,
            'planned_billable_to_date' => 200000,
            'planned_cost_to_date' => 100000,
        ]);
        // A8: 10 h actual against 20 h planned to date is 50% under the plan, outside the default ±10%
        $response->assertJsonPath('data.variance', [
            'percent' => -50,
            'threshold' => 10,
            'status' => 'under',
            'flagged' => true,
        ]);
        $response->assertJsonPath('data.people.0.planned_billable_to_date', 200000);
    }

    public function test_tracking_hides_money_without_the_view_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'resourcing:plan']);
        $project = $this->projectWithWindow($data->organization, ['is_billable' => true, 'billable_rate' => 10000]);
        $this->plannedMember($project, ['cost_rate' => 5000]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonMissingPath('data.money');
        $response->assertJsonMissingPath('data.people.0.planned_billable');
        $response->assertJsonMissingPath('data.people.0.actual_billable');
        $response->assertJsonMissingPath('data.people.0.planned_cost');
        $response->assertJsonMissingPath('data.people.0.actual_cost');
        $response->assertJsonPath('data.people.0.actual_to_date', 10 * self::HOUR);
    }

    public function test_tracking_compares_with_the_requested_version(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        [$member, $line] = $this->plannedMember($project);
        $snapshot = fn (int $seconds): array => [[
            'id' => $line->getKey(), 'member_id' => $member->getKey(), 'role_label' => null,
            'is_tentative' => false, 'note' => null, 'sort_order' => 0,
            'weeks' => ['2026-12-07' => $seconds],
        ]];
        PlanVersion::factory()->forProject($project)->create(['snapshot' => $snapshot(8 * self::HOUR)]);
        PlanVersion::factory()->forProject($project)->change(1)->create(['snapshot' => $snapshot(12 * self::HOUR)]);
        Passport::actingAs($data->user);

        // Act
        $latest = $this->getJson($this->url($data->organization, $project, 'latest'));
        $baseline = $this->getJson($this->url($data->organization, $project, 'baseline'));
        $live = $this->getJson($this->url($data->organization, $project, 'live'));

        // Assert
        $this->assertResponseCode($latest, 200);
        $latest->assertJsonPath('data.compared_to', 'latest');
        $latest->assertJsonPath('data.version.number', 1);
        $latest->assertJsonPath('data.version.kind', 'change');
        $latest->assertJsonPath('data.has_baseline', true);
        $latest->assertJsonPath('data.kpis.total_plan_seconds', 12 * self::HOUR);
        $latest->assertJsonPath('data.weeks.0.baseline_seconds', 8 * self::HOUR);
        $this->assertResponseCode($baseline, 200);
        $baseline->assertJsonPath('data.compared_to', 'baseline');
        $baseline->assertJsonPath('data.version.number', 0);
        $baseline->assertJsonPath('data.kpis.total_plan_seconds', 8 * self::HOUR);
        $this->assertResponseCode($live, 200);
        $live->assertJsonPath('data.compared_to', 'live');
        $live->assertJsonPath('data.version', null);
        $live->assertJsonPath('data.kpis.total_plan_seconds', 30 * self::HOUR);
    }

    public function test_tracking_falls_back_to_the_live_plan_without_versions(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $this->plannedMember($project);
        Passport::actingAs($data->user);

        // Act
        $latest = $this->getJson($this->url($data->organization, $project, 'latest'));
        $baseline = $this->getJson($this->url($data->organization, $project, 'baseline'));

        // Assert
        $this->assertResponseCode($latest, 200);
        $latest->assertJsonPath('data.compare', 'latest');
        $latest->assertJsonPath('data.compared_to', 'live');
        $latest->assertJsonPath('data.kpis.total_plan_seconds', 30 * self::HOUR);
        $latest->assertJsonMissingPath('data.weeks.0.baseline_seconds');
        $this->assertResponseCode($baseline, 200);
        $baseline->assertJsonPath('data.compare', 'baseline');
        $baseline->assertJsonPath('data.compared_to', 'live');
    }

    public function test_tracking_fails_for_an_unknown_compare_target(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project, 'yesterday'));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['compare']);
    }

    public function test_tracking_returns_attention_items_with_their_fix(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $roleLine = ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 8 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, $project));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.attention');
        $response->assertJsonPath('data.attention.0.type', 'unassigned_role');
        $response->assertJsonPath('data.attention.0.allocation_id', $roleLine->getKey());
        $response->assertJsonPath('data.attention.0.weeks', ['2026-12-21']);
        $response->assertJsonPath('data.attention.0.fix', [
            'action' => 'find_someone',
            'params' => ['role_label' => 'Designer', 'from' => '2026-12-21', 'to' => '2026-12-27'],
        ]);
        $response->assertJsonPath('data.sentence', 'Not started · no time logged yet · 1 thing needs attention');
        $response->assertJsonPath('data.people.0.name', 'Designer');
        $response->assertJsonPath('data.people.0.member_id', null);
    }

    public function test_tracking_needs_the_same_number_of_queries_for_many_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $smallProject = $this->projectWithWindow($data->organization, ['is_billable' => true]);
        $bigProject = $this->projectWithWindow($data->organization, ['is_billable' => true]);
        $createLine = function (Project $project): void {
            [$member] = $this->plannedMember($project);
            MemberLeave::factory()->forMember($member)
                ->between(Carbon::parse('2026-12-08'), Carbon::parse('2026-12-08'))
                ->create();
            // Time without a line on the project, from someone else
            $other = Member::factory()->forOrganization($project->organization)->create();
            TimeEntry::factory()->forMember($other)->forProject($project)
                ->startWithDuration(Carbon::parse('2026-12-09 09:00:00', 'UTC'), self::HOUR)->create();
        };
        $createLine($smallProject);
        for ($i = 0; $i < 8; $i++) {
            $createLine($bigProject);
        }
        ProjectAllocation::factory()->forProject($smallProject)->roleOnly()
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($bigProject)->roleOnly()
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 8 * self::HOUR)->create();
        PlanVersion::factory()->forProject($smallProject)->create();
        PlanVersion::factory()->forProject($bigProject)->create();
        // The versions above have empty snapshots, so compare with the live plan to see every line
        Passport::actingAs($data->user);
        // Warm up caches of the first request (permissions, membership)
        $this->getJson($this->url($data->organization, $smallProject, 'live'));

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->getJson($this->url($data->organization, $smallProject, 'live'));
        $smallQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $bigResponse = $this->getJson($this->url($data->organization, $bigProject, 'live'));
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $bigResponse->assertJsonCount(17, 'data.people');
        $this->assertSame($smallQueries, $bigQueries);
    }
}
