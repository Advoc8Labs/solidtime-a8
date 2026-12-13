<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\PlanTrackingCompare;
use App\Enums\PlanTrackingStatus;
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
use App\Service\Dto\Resourcing\PlanTrackingDto;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\PlanTrackingService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(PlanTrackingService::class)]
#[UsesClass(PlanTrackingDto::class)]
#[UsesClass(WeekService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(AllocationService::class)]
class PlanTrackingServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    /** "Today" of every test: a wednesday, so the current week starts on 2026-12-14 */
    private const string TODAY = '2026-12-16';

    private PlanTrackingService $service;

    private Organization $organization;

    /** Lines are created in plan order */
    private int $sortOrder = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::TODAY.' 12:00:00', 'UTC'));
        $this->service = app(PlanTrackingService::class);
        $this->organization = Organization::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function track(Project $project, PlanTrackingCompare $compare = PlanTrackingCompare::Live, bool $withCosts = false): PlanTrackingDto
    {
        return $this->service->track($project->refresh(), $compare, Carbon::parse(self::TODAY, 'UTC'), $withCosts);
    }

    private function project(string $startsOn = '2026-12-07', string $endsOn = '2026-12-27', array $attributes = []): Project
    {
        return Project::factory()->forOrganization($this->organization)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'plan_status' => PlanStatus::Approved,
            ...$attributes,
        ]);
    }

    private function member(array $attributes = [], string $timezone = 'Europe/Vienna'): Member
    {
        $user = User::factory()->create(['timezone' => $timezone]);

        return Member::factory()->forOrganization($this->organization)->forUser($user)->create($attributes);
    }

    /**
     * @param  array<string, int>  $weeks  Planned seconds keyed by monday (Y-m-d)
     */
    private function line(Project $project, ?Member $member, array $weeks, ?string $roleLabel = null): ProjectAllocation
    {
        $factory = ProjectAllocation::factory()->forProject($project);
        $factory = $member !== null ? $factory->forMember($member) : $factory->roleOnly($roleLabel ?? 'Designer');
        $line = $factory->create(['sort_order' => $this->sortOrder++]);
        foreach ($weeks as $weekStart => $seconds) {
            AllocationWeek::factory()->create([
                'allocation_id' => $line->getKey(),
                'week_start' => $weekStart,
                'seconds' => $seconds,
            ]);
        }

        return $line;
    }

    private function logTime(Member $member, Project $project, string $startUtc, int $seconds): void
    {
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse($startUtc, 'UTC'), $seconds)->create();
    }

    /**
     * Plan of 10h in each of the weeks of 7, 14 and 21 December: 20h are planned to date, 30h in total.
     */
    private function threeWeekPlan(): array
    {
        $project = $this->project();
        $member = $this->member();
        $this->line($project, $member, [
            '2026-12-07' => 10 * self::HOUR,
            '2026-12-14' => 10 * self::HOUR,
            '2026-12-21' => 10 * self::HOUR,
        ]);

        return [$project, $member];
    }

    // Status (§6, in the order of the rules)

    public function test_status_is_not_started_before_the_start_of_the_project_even_with_time_logged(): void
    {
        // Arrange
        $project = $this->project('2027-01-04', '2027-01-31');
        $member = $this->member();
        $this->line($project, $member, ['2027-01-04' => 10 * self::HOUR]);
        $this->logTime($member, $project, '2026-12-08 09:00:00', 2 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::NotStarted, $tracking->status);
        $this->assertSame('Not started · starts 4 Jan 2027', $tracking->sentence);
        $this->assertSame(2 * self::HOUR, $tracking->kpis['actual_to_date_seconds']);
    }

    public function test_status_is_not_started_without_actual_time(): void
    {
        // Arrange
        [$project] = $this->threeWeekPlan();

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::NotStarted, $tracking->status);
        $this->assertSame('Not started · no time logged yet', $tracking->sentence);
        $this->assertSame([], $tracking->attention);
    }

    public function test_status_is_over_budget_when_the_actual_time_is_more_than_the_total_plan(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member();
        $this->line($project, $member, ['2026-12-07' => 10 * self::HOUR]);
        $this->logTime($member, $project, '2026-12-08 09:00:00', 8 * self::HOUR);
        $this->logTime($member, $project, '2026-12-15 09:00:00', 4 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::OverBudget, $tracking->status);
        $this->assertSame('Over budget: 12h logged of 10h planned', $tracking->sentence);
        $this->assertSame(-2 * self::HOUR, $tracking->kpis['remaining_seconds']);
    }

    public function test_status_is_behind_below_85_percent_of_the_plan_to_date(): void
    {
        // Arrange
        [$project, $member] = $this->threeWeekPlan();
        $this->logTime($member, $project, '2026-12-08 09:00:00', 10 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::Behind, $tracking->status);
        $this->assertSame('Behind: 10h logged of 20h planned to date', $tracking->sentence);
    }

    public function test_status_is_ahead_above_115_percent_of_the_plan_to_date(): void
    {
        // Arrange
        [$project, $member] = $this->threeWeekPlan();
        $this->logTime($member, $project, '2026-12-08 09:00:00', 10 * self::HOUR);
        $this->logTime($member, $project, '2026-12-15 08:00:00', 14 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::Ahead, $tracking->status);
        $this->assertSame('Ahead: 24h logged of 20h planned to date', $tracking->sentence);
    }

    public function test_status_is_on_track_otherwise_with_the_kpis(): void
    {
        // Arrange
        [$project, $member] = $this->threeWeekPlan();
        $this->logTime($member, $project, '2026-12-08 09:00:00', 10 * self::HOUR);
        $this->logTime($member, $project, '2026-12-15 09:00:00', 10 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(PlanTrackingStatus::OnTrack, $tracking->status);
        $this->assertSame('On track: 20h logged of 20h planned to date', $tracking->sentence);
        $this->assertSame([
            'plan_to_date_seconds' => 20 * self::HOUR,
            'actual_to_date_seconds' => 20 * self::HOUR,
            'total_plan_seconds' => 30 * self::HOUR,
            'remaining_seconds' => 10 * self::HOUR,
            'projected_finish_seconds' => 30 * self::HOUR,
        ], $tracking->kpis);
        $this->assertSame('2026-12-14', $tracking->currentWeek);
        $this->assertSame([
            ['week_start' => '2026-12-07', 'planned_seconds' => 10 * self::HOUR, 'actual_seconds' => 10 * self::HOUR],
            ['week_start' => '2026-12-14', 'planned_seconds' => 10 * self::HOUR, 'actual_seconds' => 10 * self::HOUR],
            ['week_start' => '2026-12-21', 'planned_seconds' => 10 * self::HOUR, 'actual_seconds' => 0],
        ], $tracking->weeks);
        $this->assertCount(1, $tracking->people);
        $this->assertSame($member->getKey(), $tracking->people[0]['member_id']);
        $this->assertSame(30 * self::HOUR, $tracking->people[0]['planned_total']);
        $this->assertSame(20 * self::HOUR, $tracking->people[0]['planned_to_date']);
        $this->assertSame(20 * self::HOUR, $tracking->people[0]['actual_to_date']);
        $this->assertSame(0, $tracking->people[0]['variance']);
        $this->assertSame('on_track', $tracking->people[0]['status']);
        $this->assertNull($tracking->money);
    }

    // Attention rules (§6)

    public function test_over_capacity_moves_the_excess_to_the_next_week_with_spare_capacity(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member();
        $line = $this->line($project, $member, ['2026-12-14' => 30 * self::HOUR, '2026-12-21' => 10 * self::HOUR]);
        // 20h on another project make the firm load of the week 50h, 10h over the capacity of 40h
        $this->line(Project::factory()->forOrganization($this->organization)->create(), $member, ['2026-12-14' => 20 * self::HOUR]);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([[
            'type' => 'over_capacity',
            'allocation_id' => $line->getKey(),
            'member_id' => $member->getKey(),
            'member_name' => $member->user->name,
            'role_label' => null,
            'weeks' => ['2026-12-14'],
            'detail' => 'Over capacity in 1 week by 10h',
            'fix' => ['action' => 'upsert_cells', 'params' => ['cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-14', 'seconds' => 20 * self::HOUR],
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-21', 'seconds' => 20 * self::HOUR],
            ]]],
        ]], $tracking->attention);
    }

    public function test_over_capacity_suggests_find_someone_when_no_week_in_the_window_has_room(): void
    {
        // Arrange
        $project = $this->project('2026-12-07', '2026-12-20');
        $member = $this->member(['job_title' => 'Editor']);
        $this->line($project, $member, ['2026-12-14' => 30 * self::HOUR]);
        $this->line(Project::factory()->forOrganization($this->organization)->create(), $member, ['2026-12-14' => 20 * self::HOUR]);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertCount(1, $tracking->attention);
        $this->assertSame('over_capacity', $tracking->attention[0]['type']);
        $this->assertSame(
            ['action' => 'find_someone', 'params' => ['role_label' => 'Editor', 'from' => '2026-12-14', 'to' => '2026-12-20']],
            $tracking->attention[0]['fix']
        );
    }

    public function test_over_capacity_ignores_tentative_load_like_the_plan_grid(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member();
        $this->line($project, $member, ['2026-12-14' => 30 * self::HOUR]);
        $estimate = Project::factory()->forOrganization($this->organization)->create(['plan_status' => PlanStatus::Estimate]);
        $this->line($estimate, $member, ['2026-12-14' => 20 * self::HOUR]);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([], $tracking->attention);
    }

    public function test_unplanned_time_suggests_adding_the_member_with_their_actual_time(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member();
        $this->logTime($member, $project, '2026-12-08 09:00:00', 3 * self::HOUR);
        $this->logTime($member, $project, '2026-12-15 09:00:00', 2 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([[
            'type' => 'unplanned_time',
            'allocation_id' => null,
            'member_id' => $member->getKey(),
            'member_name' => $member->user->name,
            'role_label' => null,
            'weeks' => ['2026-12-07', '2026-12-14'],
            'detail' => '5h logged without a plan line',
            'fix' => ['action' => 'create_allocation', 'params' => [
                'member_id' => $member->getKey(),
                'total_seconds' => 5 * self::HOUR,
                'starts_on' => '2026-12-07',
                'ends_on' => '2026-12-20',
            ]],
        ]], $tracking->attention);
        $this->assertCount(1, $tracking->people);
        $this->assertSame('unplanned', $tracking->people[0]['status']);
        $this->assertSame(5 * self::HOUR, $tracking->people[0]['actual_to_date']);
        $this->assertSame(0, $tracking->people[0]['planned_total']);
    }

    public function test_under_burn_needs_two_finished_weeks_in_a_row_under_half_of_the_plan(): void
    {
        // Arrange
        $project = $this->project('2026-11-23', '2026-12-27');
        $member = $this->member();
        $line = $this->line($project, $member, [
            '2026-11-23' => 10 * self::HOUR,
            '2026-11-30' => 10 * self::HOUR,
            '2026-12-07' => 10 * self::HOUR,
            '2026-12-14' => 10 * self::HOUR,
        ]);
        $this->logTime($member, $project, '2026-11-24 09:00:00', 8 * self::HOUR);
        $this->logTime($member, $project, '2026-12-01 09:00:00', 2 * self::HOUR);
        $this->logTime($member, $project, '2026-12-08 09:00:00', 3 * self::HOUR);
        // The current week is not finished, so it does not count

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([[
            'type' => 'under_burn',
            'allocation_id' => $line->getKey(),
            'member_id' => $member->getKey(),
            'member_name' => $member->user->name,
            'role_label' => null,
            'weeks' => ['2026-11-30', '2026-12-07'],
            'detail' => 'Logged under half of the plan in 2 weeks',
            'fix' => ['action' => 'open_row_menu', 'params' => ['allocation_id' => $line->getKey()]],
        ]], $tracking->attention);
    }

    public function test_under_burn_ignores_a_single_finished_week_under_half_of_the_plan(): void
    {
        // Arrange
        $project = $this->project('2026-11-30', '2026-12-27');
        $member = $this->member();
        $this->line($project, $member, [
            '2026-11-30' => 10 * self::HOUR,
            '2026-12-07' => 10 * self::HOUR,
        ]);
        $this->logTime($member, $project, '2026-12-01 09:00:00', 2 * self::HOUR);
        $this->logTime($member, $project, '2026-12-08 09:00:00', 6 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([], $tracking->attention);
    }

    public function test_past_end_suggests_stretching_the_line_to_the_end_of_the_project(): void
    {
        // Arrange
        $project = $this->project('2026-12-07', '2026-12-20');
        $member = $this->member();
        $line = $this->line($project, $member, [
            '2026-12-14' => 10 * self::HOUR,
            '2026-12-21' => 10 * self::HOUR,
            '2026-12-28' => 5 * self::HOUR,
        ]);
        // A line that is planned entirely after the end is stretched from the start of the project
        $lateLine = $this->line($project, null, ['2027-01-04' => 4 * self::HOUR], 'Editor');

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([
            [
                'type' => 'past_end',
                'allocation_id' => $line->getKey(),
                'member_id' => $member->getKey(),
                'member_name' => $member->user->name,
                'role_label' => null,
                'weeks' => ['2026-12-21', '2026-12-28'],
                'detail' => '15h planned after the project ends (20 Dec 2026)',
                'fix' => ['action' => 'stretch', 'params' => ['ends_on' => '2026-12-20']],
            ],
            [
                'type' => 'past_end',
                'allocation_id' => $lateLine->getKey(),
                'member_id' => null,
                'member_name' => null,
                'role_label' => 'Editor',
                'weeks' => ['2027-01-04'],
                'detail' => '4h planned after the project ends (20 Dec 2026)',
                'fix' => ['action' => 'stretch', 'params' => ['ends_on' => '2026-12-20', 'starts_on' => '2026-12-07']],
            ],
        ], $tracking->attention);
    }

    public function test_unassigned_role_with_hours_in_the_next_two_weeks_suggests_find_someone(): void
    {
        // Arrange
        $project = $this->project('2026-12-07', '2027-01-31');
        $soon = $this->line($project, null, ['2026-12-21' => 8 * self::HOUR, '2027-01-11' => 8 * self::HOUR], 'Designer');
        // Hours more than 2 weeks away do not need a person yet
        $this->line($project, null, ['2027-01-11' => 8 * self::HOUR], 'Animator');

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame([[
            'type' => 'unassigned_role',
            'allocation_id' => $soon->getKey(),
            'member_id' => null,
            'member_name' => null,
            'role_label' => 'Designer',
            'weeks' => ['2026-12-21'],
            'detail' => 'Designer has 8h in the next 2 weeks and nobody assigned',
            'fix' => ['action' => 'find_someone', 'params' => [
                'role_label' => 'Designer',
                'from' => '2026-12-21',
                'to' => '2027-01-17',
            ]],
        ]], $tracking->attention);
        $this->assertSame('Not started · no time logged yet · 1 thing needs attention', $tracking->sentence);
    }

    public function test_leave_conflict_moves_the_hours_to_the_next_week_with_capacity(): void
    {
        // Arrange
        $project = $this->project('2026-12-07', '2027-01-03');
        $member = $this->member();
        $line = $this->line($project, $member, ['2026-12-21' => 8 * self::HOUR, '2026-12-28' => 8 * self::HOUR]);
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-25'))
            ->create();

        // Act
        $tracking = $this->track($project);

        // Assert: only a leave conflict, the week without capacity is not also reported as over capacity
        $this->assertSame([[
            'type' => 'leave_conflict',
            'allocation_id' => $line->getKey(),
            'member_id' => $member->getKey(),
            'member_name' => $member->user->name,
            'role_label' => null,
            'weeks' => ['2026-12-21'],
            'detail' => '8h planned in 1 week without capacity',
            'fix' => ['action' => 'upsert_cells', 'params' => ['cells' => [
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-21', 'seconds' => 0],
                ['allocation_id' => $line->getKey(), 'week_start' => '2026-12-28', 'seconds' => 16 * self::HOUR],
            ]]],
        ]], $tracking->attention);
    }

    // Actual time

    public function test_actual_time_is_grouped_by_iso_week_in_the_timezone_of_the_member(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member([], 'America/New_York');
        $this->line($project, $member, ['2026-12-07' => 5 * self::HOUR, '2026-12-14' => 5 * self::HOUR]);
        // Monday 03:00 UTC is still sunday 22:00 in New York, so it belongs to the week of 7 December
        $this->logTime($member, $project, '2026-12-14 03:00:00', self::HOUR);
        $this->logTime($member, $project, '2026-12-14 15:00:00', 2 * self::HOUR);

        // Act
        $tracking = $this->track($project);

        // Assert
        $this->assertSame(self::HOUR, $tracking->weeks[0]['actual_seconds']);
        $this->assertSame('2026-12-07', $tracking->weeks[0]['week_start']);
        $this->assertSame(2 * self::HOUR, $tracking->weeks[1]['actual_seconds']);
        $this->assertSame(3 * self::HOUR, $tracking->people[0]['actual_to_date']);
    }

    // Compare targets

    public function test_compare_latest_uses_the_latest_version_and_the_series_shows_the_baseline(): void
    {
        // Arrange
        $project = $this->project();
        $member = $this->member();
        $line = $this->line($project, $member, ['2026-12-07' => 30 * self::HOUR]);
        PlanVersion::factory()->forProject($project)->create([
            'snapshot' => [[
                'id' => $line->getKey(), 'member_id' => $member->getKey(), 'role_label' => null,
                'is_tentative' => false, 'note' => null, 'sort_order' => 0,
                'weeks' => ['2026-12-07' => 10 * self::HOUR],
            ]],
        ]);
        PlanVersion::factory()->forProject($project)->change(1)->create([
            // Weeks as a list are accepted too
            'snapshot' => [[
                'id' => $line->getKey(), 'member_id' => $member->getKey(), 'role_label' => null,
                'is_tentative' => false, 'note' => null, 'sort_order' => 0,
                'weeks' => [
                    ['week_start' => '2026-12-07', 'seconds' => 20 * self::HOUR],
                    ['week_start' => '2026-12-14', 'seconds' => 10 * self::HOUR],
                ],
            ]],
        ]);

        // Act
        $latest = $this->track($project, PlanTrackingCompare::Latest);
        $baseline = $this->track($project, PlanTrackingCompare::Baseline);
        $live = $this->track($project, PlanTrackingCompare::Live);

        // Assert
        $this->assertSame(PlanTrackingCompare::Latest, $latest->comparedTo);
        $this->assertSame(1, $latest->version?->number);
        $this->assertSame(30 * self::HOUR, $latest->kpis['total_plan_seconds']);
        $this->assertSame(
            ['week_start' => '2026-12-07', 'planned_seconds' => 20 * self::HOUR, 'actual_seconds' => 0, 'baseline_seconds' => 10 * self::HOUR],
            $latest->weeks[0]
        );
        $this->assertSame($line->getKey(), $latest->people[0]['allocation_id']);
        $this->assertSame(PlanTrackingCompare::Baseline, $baseline->comparedTo);
        $this->assertSame(0, $baseline->version?->number);
        $this->assertSame(10 * self::HOUR, $baseline->kpis['total_plan_seconds']);
        $this->assertSame(PlanTrackingCompare::Live, $live->comparedTo);
        $this->assertNull($live->version);
        $this->assertSame(30 * self::HOUR, $live->kpis['total_plan_seconds']);
    }

    public function test_compare_falls_back_to_the_live_plan_without_versions(): void
    {
        // Arrange
        [$project] = $this->threeWeekPlan();

        // Act
        $latest = $this->track($project, PlanTrackingCompare::Latest);
        $baseline = $this->track($project, PlanTrackingCompare::Baseline);

        // Assert
        $this->assertSame(PlanTrackingCompare::Latest, $latest->compare);
        $this->assertSame(PlanTrackingCompare::Live, $latest->comparedTo);
        $this->assertSame(PlanTrackingCompare::Live, $baseline->comparedTo);
        $this->assertNull($latest->version);
        $this->assertFalse($latest->hasBaseline);
        $this->assertSame(30 * self::HOUR, $latest->kpis['total_plan_seconds']);
        $this->assertArrayNotHasKey('baseline_seconds', $latest->weeks[0]);
    }

    // Money

    public function test_money_uses_the_bill_rate_chain_and_the_cost_rate_of_the_member(): void
    {
        // Arrange
        $project = $this->project(attributes: ['is_billable' => true, 'billable_rate' => 10000]);
        $member = $this->member(['cost_rate' => 5000]);
        // The rate of the project member wins over the rate of the project
        ProjectMember::factory()->forProject($project)->forMember($member)->create(['billable_rate' => 12000]);
        $this->line($project, $member, ['2026-12-07' => 10 * self::HOUR]);
        $this->logTime($member, $project, '2026-12-08 09:00:00', 4 * self::HOUR);

        // Act
        $withCosts = $this->track($project, withCosts: true);
        $withoutCosts = $this->track($project);

        // Assert
        $this->assertSame([
            'planned_billable' => 120000,
            'actual_billable' => 48000,
            'planned_cost' => 50000,
            'actual_cost' => 20000,
            'margin' => 28000,
            'planned_margin' => 70000,
            'planned_billable_to_date' => 120000,
            'planned_cost_to_date' => 50000,
        ], $withCosts->money);
        $this->assertSame([
            'planned_billable' => 120000,
            'actual_billable' => 48000,
            'planned_cost' => 50000,
            'actual_cost' => 20000,
            'planned_billable_to_date' => 120000,
            'planned_cost_to_date' => 50000,
        ], $withCosts->people[0]['money']);
        $this->assertNull($withoutCosts->money);
        $this->assertNull($withoutCosts->people[0]['money']);
    }
}
