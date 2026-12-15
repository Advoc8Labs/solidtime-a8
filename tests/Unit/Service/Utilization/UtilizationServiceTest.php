<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Utilization;

use App\Enums\ContractCapPeriod;
use App\Enums\EmploymentType;
use App\Enums\PlanStatus;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Dto\Utilization\UtilizationFiltersDto;
use App\Service\Dto\Utilization\UtilizationMonthDto;
use App\Service\Dto\Utilization\UtilizationPersonDto;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use App\Service\Utilization\UtilizationService;
use App\Service\Utilization\UtilizationTargetService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationService::class)]
#[UsesClass(UtilizationTargetService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class UtilizationServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private UtilizationService $service;

    private Organization $organization;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        // A wednesday: the current month is 2026-12, the current week starts on 2026-12-14
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        $this->service = app(UtilizationService::class);
        $this->organization = Organization::factory()->create();
        $this->viewer = $this->person();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(array $attributes = [], string $timezone = 'UTC', string $name = 'Sam'): Member
    {
        $user = User::factory()->create(['timezone' => $timezone, 'name' => $name]);

        return Member::factory()->forOrganization($this->organization)->forUser($user)->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function project(array $attributes = []): Project
    {
        return Project::factory()->forOrganization($this->organization)->create([
            'is_billable' => true,
            'is_internal' => false,
            ...$attributes,
        ]);
    }

    private function entry(Member $member, string $start, int $seconds, ?Project $project, bool $billable = true, ?Task $task = null, ?int $rate = null): void
    {
        $factory = TimeEntry::factory()->forMember($member)
            ->startWithDuration(Carbon::parse($start, 'UTC'), $seconds)
            ->state(['billable' => $billable, 'billable_rate' => $rate]);
        $factory = $task !== null ? $factory->forTask($task) : $factory->forProject($project);
        $factory->create();
    }

    private function plan(Member $member, Project $project, string $firstWeek, int $weeks, int $secondsPerWeek, bool $tentative = false): ProjectAllocation
    {
        $factory = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse($firstWeek, 'UTC'), $weeks, $secondsPerWeek);
        if ($tentative) {
            $factory = $factory->tentative();
        }

        return $factory->create();
    }

    private function report(Member $member, string $from, string $to, bool $withCosts = false): UtilizationPersonDto
    {
        $report = $this->service->report(
            $this->organization,
            $this->viewer,
            $from,
            $to,
            new UtilizationFiltersDto(memberId: $member->getKey()),
            $withCosts,
            Carbon::now('UTC'),
        );
        $this->assertCount(1, $report->people);

        return $report->people[0];
    }

    private function month(Member $member, string $month, bool $withCosts = false): UtilizationMonthDto
    {
        return $this->report($member, $month, $month, $withCosts)->months[$month];
    }

    public function test_report_has_the_months_of_the_range_and_the_current_month(): void
    {
        // Act
        $report = $this->service->report($this->organization, $this->viewer, '2026-11', '2027-02', new UtilizationFiltersDto, false, Carbon::now('UTC'));

        // Assert
        $this->assertSame(['2026-11', '2026-12', '2027-01', '2027-02'], $report->months);
        $this->assertSame('2026-12', $report->currentMonth);
        $this->assertSame(['2026-11', '2026-12', '2027-01', '2027-02'], array_keys($report->totals));
    }

    public function test_capacity_target_and_utilization_of_a_past_month(): void
    {
        // Arrange
        $member = $this->person(['utilization_target' => 80]);
        $project = $this->project();
        $this->plan($member, $project, '2026-11-02', 4, 30 * self::HOUR);
        $this->entry($member, '2026-11-03 08:00:00', 126 * self::HOUR, $project);

        // Act
        $month = $this->month($member, '2026-11');

        // Assert
        $this->assertSame(168 * self::HOUR, $month->capacitySeconds);
        $this->assertSame(intdiv(168 * self::HOUR * 80, 100), $month->targetSeconds);
        $this->assertSame(120 * self::HOUR, $month->plannedBillableSeconds);
        $this->assertSame(126 * self::HOUR, $month->actualBillableSeconds);
        $this->assertSame(75, $month->utilization);
        $this->assertSame(71, $month->plannedUtilization);
        $this->assertSame(-5, $month->variance);
        $this->assertSame([], $month->flags);
        $this->assertNull($month->money);
    }

    public function test_current_month_has_utilization_to_date_and_full_month(): void
    {
        // Arrange: FTE, 8 h per weekday, target 80%. Today is wednesday 2026-12-16.
        $member = $this->person(['utilization_target' => 80, 'employment_type' => EmploymentType::Fte]);
        $project = $this->project();
        // Leave on monday 7 and tuesday 8 (before today) and on monday 21 (after today), a holiday on friday 25
        MemberLeave::factory()->forMember($member)->between(Carbon::parse('2026-12-07'), Carbon::parse('2026-12-08'))->create();
        MemberLeave::factory()->forMember($member)->between(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-21'))->create();
        OrganizationHoliday::factory()->forOrganization($this->organization)->on(Carbon::parse('2026-12-25'))->create();
        $this->entry($member, '2026-12-02 08:00:00', 60 * self::HOUR, $project);

        // Act
        $month = $this->month($member, '2026-12');

        // Assert
        // Full month: 23 weekdays − 3 days of leave − 1 holiday = 19 days. To date: 12 weekdays up to the 16th − 2 days of leave = 10 days
        $this->assertSame(19 * 8 * self::HOUR, $month->capacitySeconds);
        $this->assertSame(10 * 8 * self::HOUR, $month->capacityToDateSeconds);
        $this->assertSame(39, $month->utilization);
        $this->assertSame(75, $month->utilizationToDate);
        $this->assertGreaterThan($month->utilization, $month->utilizationToDate);
        $this->assertSame(-41, $month->variance);
        $this->assertSame(-5, $month->varianceToDate);
    }

    public function test_past_month_to_date_figures_equal_the_full_month_and_future_months_have_none(): void
    {
        // Arrange
        $member = $this->person(['utilization_target' => 80]);
        $project = $this->project();
        $this->entry($member, '2026-11-03 08:00:00', 126 * self::HOUR, $project);
        $this->plan($member, $project, '2027-01-04', 4, 30 * self::HOUR);

        // Act
        $person = $this->report($member, '2026-11', '2027-01');

        // Assert
        $november = $person->months['2026-11'];
        $this->assertSame($november->capacitySeconds, $november->capacityToDateSeconds);
        $this->assertSame(75, $november->utilization);
        $this->assertSame($november->utilization, $november->utilizationToDate);
        $this->assertSame($november->variance, $november->varianceToDate);
        $january = $person->months['2027-01'];
        $this->assertSame(0, $january->capacityToDateSeconds);
        $this->assertNull($january->utilizationToDate);
        $this->assertNull($january->varianceToDate);
        $this->assertNotNull($january->plannedUtilization);
    }

    public function test_totals_have_utilization_to_date(): void
    {
        // Arrange: two people with 8 h per weekday, 12 weekdays up to wednesday 2026-12-16
        $first = $this->person(['utilization_target' => 80, 'department' => 'Creative']);
        $second = $this->person(['utilization_target' => 60, 'department' => 'Creative']);
        $project = $this->project();
        $this->entry($first, '2026-12-02 08:00:00', 48 * self::HOUR, $project);
        $this->entry($second, '2026-12-02 08:00:00', 24 * self::HOUR, $project);

        // Act
        $report = $this->service->report(
            $this->organization,
            $this->viewer,
            '2026-12',
            '2026-12',
            new UtilizationFiltersDto(department: 'creative'),
            false,
            Carbon::now('UTC'),
        );

        // Assert
        $totals = $report->totals['2026-12'];
        $this->assertSame(2 * 96 * self::HOUR, $totals->capacityToDateSeconds);
        $this->assertSame(38, $totals->utilizationToDate);
        $this->assertSame(20, $totals->utilization);
        $this->assertSame(-32, $totals->varianceToDate);
    }

    public function test_a_week_across_a_month_boundary_is_split_by_working_days(): void
    {
        // Arrange
        $fiveDays = $this->person();
        $mondaysOnly = $this->person(['working_days' => ['monday']]);
        $project = $this->project();
        // Monday 2026-11-30: monday in november, tuesday to friday in december
        $this->plan($fiveDays, $project, '2026-11-30', 1, 40 * self::HOUR);
        $this->plan($mondaysOnly, $project, '2026-11-30', 1, 8 * self::HOUR);

        // Act
        $fiveDaysPerson = $this->report($fiveDays, '2026-11', '2026-12');
        $mondaysOnlyPerson = $this->report($mondaysOnly, '2026-11', '2026-12');

        // Assert
        $this->assertSame(8 * self::HOUR, $fiveDaysPerson->months['2026-11']->plannedBillableSeconds);
        $this->assertSame(32 * self::HOUR, $fiveDaysPerson->months['2026-12']->plannedBillableSeconds);
        $this->assertSame(8 * self::HOUR, $mondaysOnlyPerson->months['2026-11']->plannedBillableSeconds);
        $this->assertSame(0, $mondaysOnlyPerson->months['2026-12']->plannedBillableSeconds);
    }

    public function test_planned_time_is_split_into_billable_internal_and_tentative(): void
    {
        // Arrange
        $member = $this->person();
        $this->plan($member, $this->project(), '2027-01-04', 1, 10 * self::HOUR);
        $this->plan($member, $this->project(['is_internal' => true]), '2027-01-04', 1, 4 * self::HOUR);
        $this->plan($member, $this->project(['is_billable' => false]), '2027-01-04', 1, 3 * self::HOUR);
        $this->plan($member, $this->project(), '2027-01-04', 1, 6 * self::HOUR, true);
        $this->plan($member, $this->project(['plan_status' => PlanStatus::Estimate]), '2027-01-04', 1, 2 * self::HOUR);

        // Act
        $month = $this->month($member, '2027-01');

        // Assert
        $this->assertSame(10 * self::HOUR, $month->plannedBillableSeconds);
        $this->assertSame(4 * self::HOUR, $month->plannedInternalSeconds);
        $this->assertSame(8 * self::HOUR, $month->plannedTentativeSeconds);
        // Future month: no actual utilization
        $this->assertNull($month->utilization);
        $this->assertSame(6, $month->plannedUtilization);
    }

    public function test_internal_project_internal_task_and_no_project_are_internal_even_if_billable(): void
    {
        // Arrange
        $member = $this->person();
        $client = $this->project();
        $internal = $this->project(['is_internal' => true]);
        $internalTask = Task::factory()->forProject($client)->forOrganization($this->organization)->create(['is_internal' => true]);
        $this->entry($member, '2026-11-02 08:00:00', 2 * self::HOUR, $internal);
        $this->entry($member, '2026-11-03 08:00:00', 3 * self::HOUR, $client, true, $internalTask);
        $this->entry($member, '2026-11-04 08:00:00', 1 * self::HOUR, null);
        $this->entry($member, '2026-11-05 08:00:00', 5 * self::HOUR, $client);
        $this->entry($member, '2026-11-06 08:00:00', 4 * self::HOUR, $client, false);

        // Act
        $month = $this->month($member, '2026-11');

        // Assert
        $this->assertSame(5 * self::HOUR, $month->actualBillableSeconds);
        $this->assertSame(4 * self::HOUR, $month->actualNonBillableSeconds);
        $this->assertSame(6 * self::HOUR, $month->actualInternalSeconds);
    }

    public function test_tracked_time_is_grouped_by_the_month_in_the_timezone_of_the_member(): void
    {
        // Arrange
        $newYork = $this->person([], 'America/New_York');
        $vienna = $this->person([], 'Europe/Vienna');
        $project = $this->project();
        // 2026-11-30 22:00 in New York
        $this->entry($newYork, '2026-12-01 03:00:00', self::HOUR, $project);
        // 2026-12-01 00:30 in Vienna
        $this->entry($vienna, '2026-11-30 23:30:00', self::HOUR, $project);

        // Act
        $newYorkPerson = $this->report($newYork, '2026-11', '2026-12');
        $viennaPerson = $this->report($vienna, '2026-11', '2026-12');

        // Assert
        $this->assertSame(self::HOUR, $newYorkPerson->months['2026-11']->actualBillableSeconds);
        $this->assertSame(0, $newYorkPerson->months['2026-12']->actualBillableSeconds);
        $this->assertSame(0, $viennaPerson->months['2026-11']->actualBillableSeconds);
        $this->assertSame(self::HOUR, $viennaPerson->months['2026-12']->actualBillableSeconds);
    }

    public function test_break_entries_do_not_count(): void
    {
        // Arrange
        $member = $this->person();
        TimeEntry::factory()->forMember($member)->isBreak()
            ->startWithDuration(Carbon::parse('2026-11-03 12:00:00', 'UTC'), self::HOUR)->create();

        // Act
        $month = $this->month($member, '2026-11');

        // Assert
        $this->assertSame(0, $month->actualInternalSeconds);
    }

    public function test_under_target_flag_in_a_completed_month(): void
    {
        // Arrange
        $under = $this->person(['utilization_target' => 80]);
        $close = $this->person(['utilization_target' => 80]);
        $project = $this->project();
        $this->plan($under, $project, '2026-11-02', 1, self::HOUR);
        $this->plan($close, $project, '2026-11-02', 1, self::HOUR);
        $this->entry($under, '2026-11-03 08:00:00', 100 * self::HOUR, $project);
        $this->entry($close, '2026-11-03 08:00:00', 126 * self::HOUR, $project);

        // Act
        $underMonth = $this->month($under, '2026-11');
        $closeMonth = $this->month($close, '2026-11');

        // Assert
        $this->assertSame(60, $underMonth->utilization);
        $this->assertSame(-20, $underMonth->variance);
        $this->assertContains('under_target', $underMonth->flags);
        $this->assertNotContains('under_target', $closeMonth->flags);
    }

    public function test_under_target_is_not_flagged_in_the_current_month(): void
    {
        // Arrange
        $member = $this->person(['utilization_target' => 80]);

        // Act
        $month = $this->month($member, '2026-12');

        // Assert
        $this->assertSame(0, $month->utilization);
        $this->assertNotContains('under_target', $month->flags);
    }

    public function test_over_capacity_flag(): void
    {
        // Arrange
        $member = $this->person();
        $project = $this->project();
        $this->plan($member, $project, '2026-11-02', 1, self::HOUR);
        $this->entry($member, '2026-11-02 08:00:00', 170 * self::HOUR, $project);
        $other = $this->person();
        $this->plan($other, $project, '2026-11-02', 1, self::HOUR);
        $this->entry($other, '2026-11-02 08:00:00', 160 * self::HOUR, $project);

        // Act
        $month = $this->month($member, '2026-11');
        $otherMonth = $this->month($other, '2026-11');

        // Assert
        $this->assertContains('over_capacity', $month->flags);
        $this->assertNotContains('over_capacity', $otherMonth->flags);
    }

    public function test_off_plan_flag_when_more_than_a_fifth_of_the_time_is_on_projects_without_a_plan_line(): void
    {
        // Arrange
        $offPlan = $this->person();
        $onPlan = $this->person();
        $planned = $this->project();
        $unplanned = $this->project();
        $this->plan($offPlan, $planned, '2026-11-02', 1, 10 * self::HOUR);
        $this->plan($onPlan, $planned, '2026-11-02', 1, 10 * self::HOUR);
        $this->entry($offPlan, '2026-11-03 08:00:00', 10 * self::HOUR, $planned);
        $this->entry($offPlan, '2026-11-04 08:00:00', 5 * self::HOUR, $unplanned);
        $this->entry($onPlan, '2026-11-03 08:00:00', 10 * self::HOUR, $planned);
        $this->entry($onPlan, '2026-11-04 08:00:00', 1 * self::HOUR, null);

        // Act
        $offPlanMonth = $this->month($offPlan, '2026-11');
        $onPlanMonth = $this->month($onPlan, '2026-11');

        // Assert
        $this->assertSame(['off_plan'], $offPlanMonth->flags);
        $this->assertSame([], $onPlanMonth->flags);
    }

    public function test_bench_flag_in_a_future_month(): void
    {
        // Arrange
        $bench = $this->person(['utilization_target' => 80]);
        $booked = $this->person(['utilization_target' => 80]);
        $project = $this->project();
        $this->plan($bench, $project, '2027-01-11', 1, 10 * self::HOUR);
        $this->plan($booked, $project, '2027-01-04', 4, 35 * self::HOUR);

        // Act
        $benchMonth = $this->month($bench, '2027-01');
        $bookedMonth = $this->month($booked, '2027-01');

        // Assert
        $this->assertSame(6, $benchMonth->plannedUtilization);
        $this->assertSame(-74, $benchMonth->variance);
        $this->assertSame(['bench'], $benchMonth->flags);
        $this->assertSame(83, $bookedMonth->plannedUtilization);
        $this->assertSame([], $bookedMonth->flags);
    }

    public function test_month_contract_cap_flags(): void
    {
        // Arrange
        $near = $this->person(['contract_cap_seconds' => 100 * self::HOUR, 'contract_cap_period' => ContractCapPeriod::Month, 'employment_type' => EmploymentType::Freelance]);
        $over = $this->person(['contract_cap_seconds' => 100 * self::HOUR, 'contract_cap_period' => ContractCapPeriod::Month, 'employment_type' => EmploymentType::Freelance]);
        $project = $this->project();
        $this->plan($near, $project, '2026-11-02', 4, 25 * self::HOUR);
        $this->plan($over, $project, '2026-11-02', 4, 25 * self::HOUR);
        $this->entry($near, '2026-11-03 08:00:00', 95 * self::HOUR, $project);
        $this->entry($over, '2026-11-03 08:00:00', 101 * self::HOUR, $project);

        // Act
        $nearPerson = $this->report($near, '2026-11', '2026-11');
        $overMonth = $this->month($over, '2026-11');

        // Assert
        $this->assertSame(100 * self::HOUR, $nearPerson->contractCapSeconds);
        $this->assertSame('month', $nearPerson->contractCapPeriod);
        $this->assertSame(95 * self::HOUR, $nearPerson->months['2026-11']->contractCapUsedSeconds);
        $this->assertSame(['cap_near'], $nearPerson->months['2026-11']->flags);
        $this->assertSame(101 * self::HOUR, $overMonth->contractCapUsedSeconds);
        $this->assertSame(['cap_over'], $overMonth->flags);
    }

    public function test_contract_cap_counts_from_the_start_of_the_availability_window(): void
    {
        // Arrange
        $member = $this->person([
            'employment_type' => EmploymentType::Freelance,
            'available_from' => '2026-10-01',
            'contract_cap_seconds' => 200 * self::HOUR,
            'contract_cap_period' => ContractCapPeriod::Contract,
        ]);
        $project = $this->project();
        $this->plan($member, $project, '2026-10-05', 1, self::HOUR);
        // Before the contract: does not count
        $this->entry($member, '2026-09-07 08:00:00', 50 * self::HOUR, $project);
        // Before the range, in the contract
        $this->entry($member, '2026-10-05 08:00:00', 150 * self::HOUR, $project);
        $this->entry($member, '2026-11-02 08:00:00', 40 * self::HOUR, $project);
        // Current month: nothing tracked yet, 20 hours planned
        $this->plan($member, $this->project(), '2026-12-21', 1, 20 * self::HOUR);

        // Act
        $person = $this->report($member, '2026-11', '2026-12');

        // Assert
        $this->assertSame(190 * self::HOUR, $person->months['2026-11']->contractCapUsedSeconds);
        $this->assertContains('cap_near', $person->months['2026-11']->flags);
        $this->assertSame(210 * self::HOUR, $person->months['2026-12']->contractCapUsedSeconds);
        $this->assertContains('cap_over', $person->months['2026-12']->flags);
    }

    public function test_plan_accuracy_over_the_completed_weeks(): void
    {
        // Arrange
        $member = $this->person();
        $unplannedMember = $this->person();
        $planned = $this->project();
        $other = $this->project();
        // Week of 2026-12-07 (completed) and week of 2026-12-14 (current, not counted)
        $this->plan($member, $planned, '2026-12-07', 2, 10 * self::HOUR);
        $this->entry($member, '2026-12-08 09:00:00', 8 * self::HOUR, $planned);
        $this->entry($member, '2026-12-09 09:00:00', 2 * self::HOUR, $other);
        $this->entry($unplannedMember, '2026-12-09 09:00:00', 2 * self::HOUR, $other);

        // Act
        $person = $this->report($member, '2026-12', '2026-12');
        $unplannedPerson = $this->report($unplannedMember, '2026-12', '2026-12');

        // Assert
        // 1 − (|8 − 10| + |2 − 0|) ÷ 10
        $this->assertSame(60, $person->planAccuracy);
        $this->assertNull($unplannedPerson->planAccuracy);
    }

    public function test_plan_accuracy_is_at_least_zero(): void
    {
        // Arrange
        $member = $this->person();
        $planned = $this->project();
        $this->plan($member, $planned, '2026-11-02', 1, 2 * self::HOUR);
        $this->entry($member, '2026-11-03 09:00:00', 10 * self::HOUR, $planned);

        // Act
        $person = $this->report($member, '2026-11', '2026-11');

        // Assert
        $this->assertSame(0, $person->planAccuracy);
    }

    public function test_money_uses_the_rates_of_the_time_entries_and_the_cost_rate(): void
    {
        // Arrange
        $member = $this->person(['cost_rate' => 5000]);
        $withoutRates = $this->person();
        $project = $this->project();
        $this->entry($member, '2026-11-03 08:00:00', 2 * self::HOUR, $project, true, null, 10000);
        $this->entry($member, '2026-11-04 08:00:00', 1 * self::HOUR, $project, false);
        $this->entry($withoutRates, '2026-11-03 08:00:00', 2 * self::HOUR, $project, true, null, null);

        // Act
        $month = $this->month($member, '2026-11', true);
        $withoutRatesMonth = $this->month($withoutRates, '2026-11', true);

        // Assert
        $this->assertNotNull($month->money);
        $this->assertSame(20000, $month->money->revenue);
        $this->assertSame(15000, $month->money->cost);
        $this->assertSame(5000, $month->money->margin);
        $this->assertNotNull($withoutRatesMonth->money);
        $this->assertNull($withoutRatesMonth->money->revenue);
        $this->assertNull($withoutRatesMonth->money->cost);
        $this->assertNull($withoutRatesMonth->money->margin);
    }

    public function test_totals_sum_the_people_shown(): void
    {
        // Arrange
        $withTarget = $this->person(['utilization_target' => 80, 'department' => 'Creative']);
        $withoutTarget = $this->person(['department' => 'Creative']);
        $project = $this->project();
        $this->entry($withTarget, '2026-11-03 08:00:00', 84 * self::HOUR, $project);
        $this->entry($withoutTarget, '2026-11-03 08:00:00', 10 * self::HOUR, $project, false);

        // Act
        $report = $this->service->report(
            $this->organization,
            $this->viewer,
            '2026-11',
            '2026-11',
            new UtilizationFiltersDto(department: 'creative'),
            false,
            Carbon::now('UTC'),
        );

        // Assert
        $this->assertCount(2, $report->people);
        $totals = $report->totals['2026-11'];
        $this->assertSame(2 * 168 * self::HOUR, $totals->capacitySeconds);
        $this->assertSame(intdiv(168 * self::HOUR * 80, 100), $totals->targetSeconds);
        $this->assertSame(84 * self::HOUR, $totals->actualBillableSeconds);
        $this->assertSame(10 * self::HOUR, $totals->actualNonBillableSeconds);
        $this->assertSame(25, $totals->utilization);
        $this->assertSame(-55, $totals->variance);
        $this->assertSame([], $totals->flags);
    }

    public function test_people_are_sorted_by_department_then_name_with_nulls_last(): void
    {
        // Arrange
        $this->viewer->update(['department' => 'Zeta']);
        $noDepartment = $this->person([], 'UTC', 'Alex');
        $creativeB = $this->person(['department' => 'Creative'], 'UTC', 'Bea');
        $creativeA = $this->person(['department' => 'creative'], 'UTC', 'Ada');
        $accounts = $this->person(['department' => 'Accounts'], 'UTC', 'Zoe');

        // Act
        $report = $this->service->report($this->organization, $this->viewer, '2026-12', '2026-12', new UtilizationFiltersDto, false, Carbon::now('UTC'));

        // Assert
        $this->assertSame([
            $accounts->getKey(),
            $creativeA->getKey(),
            $creativeB->getKey(),
            $this->viewer->getKey(),
            $noDepartment->getKey(),
        ], array_map(fn (UtilizationPersonDto $person): string => $person->memberId, $report->people));
    }

    public function test_filters_by_type_and_placeholders(): void
    {
        // Arrange
        $freelancer = $this->person(['employment_type' => EmploymentType::Freelance]);
        $placeholderUser = User::factory()->placeholder()->create(['timezone' => 'UTC']);
        $placeholder = Member::factory()->forOrganization($this->organization)->forUser($placeholderUser)
            ->create(['employment_type' => EmploymentType::Freelance]);

        // Act
        $withPlaceholders = $this->service->report($this->organization, $this->viewer, '2026-12', '2026-12', new UtilizationFiltersDto(type: EmploymentType::Freelance), false, Carbon::now('UTC'));
        $withoutPlaceholders = $this->service->report($this->organization, $this->viewer, '2026-12', '2026-12', new UtilizationFiltersDto(type: EmploymentType::Freelance, includePlaceholders: false), false, Carbon::now('UTC'));

        // Assert
        $this->assertEqualsCanonicalizing(
            [$freelancer->getKey(), $placeholder->getKey()],
            array_map(fn (UtilizationPersonDto $person): string => $person->memberId, $withPlaceholders->people)
        );
        $this->assertSame(
            [$freelancer->getKey()],
            array_map(fn (UtilizationPersonDto $person): string => $person->memberId, $withoutPlaceholders->people)
        );
    }
}
