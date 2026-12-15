<?php

declare(strict_types=1);

namespace App\Service\Utilization;

use App\Enums\ContractCapPeriod;
use App\Enums\PlanStatus;
use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Service\Dto\Utilization\UtilizationFiltersDto;
use App\Service\Dto\Utilization\UtilizationMemberDetailDto;
use App\Service\Dto\Utilization\UtilizationMoneyDto;
use App\Service\Dto\Utilization\UtilizationMonthDto;
use App\Service\Dto\Utilization\UtilizationPersonDto;
use App\Service\Dto\Utilization\UtilizationProjectDto;
use App\Service\Dto\Utilization\UtilizationReportDto;
use App\Service\Dto\Utilization\UtilizationTargetDto;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use App\Service\TimezoneService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Billable utilization per person per month (U-D1 to U-D10): capacity, target, planned and tracked time, flags,
 * plan accuracy and money. The number of queries does not depend on the number of people, projects or months.
 *
 * Tracked time is grouped by the month (and ISO week) of its start in the timezone of the member's user, like the
 * resourcing load (LoadService). Break entries never count, a running entry counts until now.
 *
 * @phpstan-type PlannedFigures array{billable: int, internal: int, tentative: int, firm: int}
 * @phpstan-type ActualFigures array{billable: int, non_billable: int, internal: int, total: int, off_plan: int, rate_seconds: int, rated_billable_seconds: int}
 * @phpstan-type ProjectFigures array{firm: int, tentative: int, billable: int, non_billable: int, internal: int}
 * @phpstan-type Computed array{
 *     people: array<string, UtilizationPersonDto>,
 *     projects: array<string, array<string, array<string, ProjectFigures>>>,
 *     lines: array<string, array<string, true>>,
 * }
 */
class UtilizationService
{
    /**
     * under_target: actual utilization more than this many points under the target in a completed month.
     * Default only: the organization's utilization_amber_points setting decides (A8).
     */
    public const int UNDER_TARGET_POINTS = 10;

    /** bench: firm planned utilization more than this many points under the target in the current or a future month */
    public const int BENCH_POINTS = 10;

    /** off_plan: more than this percentage of the tracked time is on projects without a plan line of the person */
    public const int OFF_PLAN_PERCENT = 20;

    /** cap_near: at least this percentage of the contract cap is used or planned */
    public const int CAP_NEAR_PERCENT = 90;

    public const string FLAG_UNDER_TARGET = 'under_target';

    public const string FLAG_OVER_CAPACITY = 'over_capacity';

    public const string FLAG_OFF_PLAN = 'off_plan';

    public const string FLAG_BENCH = 'bench';

    public const string FLAG_CAP_NEAR = 'cap_near';

    public const string FLAG_CAP_OVER = 'cap_over';

    private const string CATEGORY_BILLABLE = 'billable';

    private const string CATEGORY_NON_BILLABLE = 'non_billable';

    private const string CATEGORY_INTERNAL = 'internal';

    public function __construct(
        private readonly CapacityService $capacityService,
        private readonly UtilizationTargetService $targetService,
        private readonly WeekService $weekService,
        private readonly TimezoneService $timezoneService,
    ) {}

    /**
     * The utilization report of the people that pass the filters, for every month from $fromMonth to $toMonth.
     *
     * @param  string  $fromMonth  First month (Y-m)
     * @param  string  $toMonth  Last month (Y-m), not before $fromMonth
     * @param  CarbonInterface|null  $today  Defaults to now in the timezone of the viewer
     */
    public function report(
        Organization $organization,
        Member $viewer,
        string $fromMonth,
        string $toMonth,
        UtilizationFiltersDto $filters,
        bool $withCosts,
        ?CarbonInterface $today = null,
    ): UtilizationReportDto {
        $today ??= Carbon::now($this->timezoneService->getTimezoneFromUser($viewer->user));
        $monthKeys = $this->monthKeysBetween($fromMonth, $toMonth);
        $currentMonth = $today->format('Y-m');

        $members = $this->members($organization, $filters);
        $computed = $this->compute($organization, $members, $monthKeys, $withCosts, $today);

        $people = array_values($computed['people']);
        usort($people, function (UtilizationPersonDto $a, UtilizationPersonDto $b): int {
            $departmentA = $a->department;
            $departmentB = $b->department;
            if ($departmentA !== $departmentB) {
                if ($departmentA === null) {
                    return 1;
                }
                if ($departmentB === null) {
                    return -1;
                }
                $byDepartment = strcasecmp($departmentA, $departmentB);
                if ($byDepartment !== 0) {
                    return $byDepartment;
                }
            }
            $byName = strcasecmp($a->name, $b->name);

            return $byName !== 0 ? $byName : strcmp($a->memberId, $b->memberId);
        });

        return new UtilizationReportDto(
            months: $monthKeys,
            currentMonth: $currentMonth,
            people: $people,
            totals: $this->totals($people, $monthKeys, $currentMonth, $withCosts),
        );
    }

    /**
     * One person in one month: the month figures, the per-project breakdown (planned firm and tentative against tracked
     * billable, non-billable and internal time) and the plan accuracy over the completed weeks of the month.
     *
     * @param  string  $month  Month (Y-m)
     */
    public function memberDetail(Organization $organization, Member $member, string $month, bool $withCosts, CarbonInterface $today): UtilizationMemberDetailDto
    {
        $member->loadMissing('user');
        $members = new Collection([$member]);
        $computed = $this->compute($organization, $members, [$month], $withCosts, $today);
        $memberId = $member->getKey();
        $person = $computed['people'][$memberId];

        $figuresByProject = $computed['projects'][$memberId][$month] ?? [];
        $noProjectSeconds = 0;
        $projectIds = [];
        foreach ($figuresByProject as $projectId => $figures) {
            if ($projectId === '') {
                $noProjectSeconds = $figures['internal'] + $figures['billable'] + $figures['non_billable'];

                continue;
            }
            $projectIds[] = $projectId;
        }

        $projectRows = DB::table('projects')
            ->leftJoin('clients', 'clients.id', '=', 'projects.client_id')
            ->whereIn('projects.id', $projectIds)
            ->select([
                'projects.id as id',
                'projects.name as name',
                'projects.color as color',
                'projects.is_billable as is_billable',
                'projects.is_internal as is_internal',
                'clients.name as client_name',
            ])
            ->get();

        $projects = [];
        foreach ($projectRows as $row) {
            /** @var object{id: string, name: string, color: string, is_billable: mixed, is_internal: mixed, client_name: string|null} $row */
            $figures = $figuresByProject[$row->id];
            $projects[] = new UtilizationProjectDto(
                projectId: $row->id,
                name: $row->name,
                color: $row->color,
                clientName: $row->client_name,
                isInternal: $this->toBool($row->is_internal),
                isBillable: $this->toBool($row->is_billable),
                plannedFirmSeconds: $figures['firm'],
                plannedTentativeSeconds: $figures['tentative'],
                actualBillableSeconds: $figures['billable'],
                actualNonBillableSeconds: $figures['non_billable'],
                actualInternalSeconds: $figures['internal'],
                onPlan: isset($computed['lines'][$memberId][$row->id]),
            );
        }
        usort($projects, function (UtilizationProjectDto $a, UtilizationProjectDto $b): int {
            if ($a->totalSeconds() !== $b->totalSeconds()) {
                return $b->totalSeconds() <=> $a->totalSeconds();
            }
            $byName = strcasecmp($a->name, $b->name);

            return $byName !== 0 ? $byName : strcmp($a->projectId, $b->projectId);
        });

        return new UtilizationMemberDetailDto(
            month: $month,
            currentMonth: $today->format('Y-m'),
            person: $person,
            figures: $person->months[$month],
            projects: $projects,
            noProjectSeconds: $noProjectSeconds,
        );
    }

    /**
     * Capacity, firm planned billable time and tracked billable time per member and ISO week (weekly digest, U-D11).
     * Same rules as the monthly report: planned billable = firm lines on billable projects that are not internal,
     * tracked billable = billable entries that are not internal, in the week of the member's user timezone.
     * Needs a fixed number of queries.
     *
     * @param  non-empty-list<string>  $weekKeys  Sorted week keys (Y-m-d of the monday)
     * @return array<string, array<string, array{capacity: int, planned_billable: int, actual_billable: int}>> Keyed by member ID, then by week key; every member of the filters and every week is set
     */
    public function weeklyFigures(Organization $organization, UtilizationFiltersDto $filters, array $weekKeys): array
    {
        $members = $this->members($organization, $filters);
        if ($members->isEmpty()) {
            return [];
        }
        $memberIds = array_values(array_map(fn (Member $member): string => $member->getKey(), $members->all()));
        $wantedWeeks = array_flip($weekKeys);
        $firstWeek = $weekKeys[0];
        $lastWeek = $weekKeys[count($weekKeys) - 1];

        $capacities = $this->capacityService->capacitiesFor($members, $weekKeys);
        /** @var array<string, array<string, array{capacity: int, planned_billable: int, actual_billable: int}>> $result */
        $result = [];
        foreach ($memberIds as $memberId) {
            foreach ($weekKeys as $weekKey) {
                $result[$memberId][$weekKey] = [
                    'capacity' => isset($capacities[$memberId][$weekKey]) ? $capacities[$memberId][$weekKey]->seconds : 0,
                    'planned_billable' => 0,
                    'actual_billable' => 0,
                ];
            }
        }

        foreach ($this->plannedRows($memberIds, $firstWeek, $lastWeek) as $row) {
            if ($row['is_tentative'] || $row['is_internal'] || ! $row['is_billable'] || ! isset($wantedWeeks[$row['week_key']])) {
                continue;
            }
            if (! isset($result[$row['member_id']][$row['week_key']])) {
                continue;
            }
            $figures = $result[$row['member_id']][$row['week_key']];
            $figures['planned_billable'] += $row['seconds'];
            $result[$row['member_id']][$row['week_key']] = $figures;
        }

        $rangeStart = Carbon::parse($firstWeek, 'UTC');
        $rangeEnd = Carbon::parse($lastWeek, 'UTC')->addDays(6);
        foreach ($this->actualRows($members, $rangeStart, $rangeEnd) as $row) {
            if ($row['category'] !== self::CATEGORY_BILLABLE || ! isset($wantedWeeks[$row['week_key']])) {
                continue;
            }
            if (! isset($result[$row['member_id']][$row['week_key']])) {
                continue;
            }
            $figures = $result[$row['member_id']][$row['week_key']];
            $figures['actual_billable'] += $row['seconds'];
            $result[$row['member_id']][$row['week_key']] = $figures;
        }

        return $result;
    }

    /**
     * Months from the first to the last month, both included.
     *
     * @return non-empty-list<string>
     */
    public function monthKeysBetween(string $fromMonth, string $toMonth): array
    {
        $current = Carbon::parse($fromMonth.'-01', 'UTC');
        $last = Carbon::parse($toMonth.'-01', 'UTC');
        $months = [$current->format('Y-m')];
        $current->addMonthNoOverflow();
        while ($current->lte($last)) {
            $months[] = $current->format('Y-m');
            $current->addMonthNoOverflow();
        }

        return $months;
    }

    /**
     * Members of the organization that pass the filters, with their user.
     *
     * @return Collection<int, Member>
     */
    private function members(Organization $organization, UtilizationFiltersDto $filters): Collection
    {
        $query = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user');
        if (! $filters->includePlaceholders) {
            $query->whereHas('user', function (Builder|Relation $query): void {
                /** @var Builder<User> $query */
                $query->where('is_placeholder', '=', false);
            });
        }
        if ($filters->type !== null) {
            $query->where('employment_type', '=', $filters->type->value);
        }
        if ($filters->department !== null) {
            $query->whereRaw('lower(department) = lower(?)', [$filters->department]);
        }
        if ($filters->memberId !== null) {
            $query->whereKey($filters->memberId);
        }

        return $query->get();
    }

    /**
     * Figures of the members in the months, with a fixed number of queries.
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @param  non-empty-list<string>  $monthKeys  Sorted months (Y-m)
     * @return Computed
     */
    private function compute(Organization $organization, Collection $members, array $monthKeys, bool $withCosts, CarbonInterface $today): array
    {
        if ($members->isEmpty()) {
            return ['people' => [], 'projects' => [], 'lines' => []];
        }

        $currentMonth = $today->format('Y-m');
        $currentWeek = $this->weekService->weekKey($today);
        $rangeStart = Carbon::parse($monthKeys[0].'-01', 'UTC');
        $rangeEnd = Carbon::parse($monthKeys[count($monthKeys) - 1].'-01', 'UTC')->endOfMonth()->startOfDay();
        $rangeStartKey = $rangeStart->format(WeekService::DATE_FORMAT);
        $wantedMonths = array_flip($monthKeys);
        // Plan accuracy (U-D8) uses the completed weeks whose monday is in the range
        $accuracyWeeks = [];
        foreach ($this->weekService->weekKeysBetween($rangeStart, $rangeEnd) as $weekKey) {
            if ($weekKey >= $rangeStartKey && $weekKey < $currentWeek) {
                $accuracyWeeks[$weekKey] = true;
            }
        }

        $memberIds = array_values(array_map(fn (Member $member): string => $member->getKey(), $members->all()));
        $membersById = [];
        foreach ($members as $member) {
            $membersById[$member->getKey()] = $member;
        }

        $targets = $this->targetService->targetsFor($organization, $members);
        $capacities = $this->capacityService->capacitiesByMonth($members, $monthKeys);
        // A8: capacity to date of the current month (working days up to and including today, same leave and holiday
        // rules), so a month that is not over yet can also be compared with the time that could have been tracked
        $capacitiesToDate = isset($wantedMonths[$currentMonth])
            ? $this->capacityService->capacitiesByMonth($members, [$currentMonth], $today->format(WeekService::DATE_FORMAT))
            : [];
        $lines = $this->planLines($memberIds);

        /** @var array<string, array<string, PlannedFigures>> $planned */
        $planned = [];
        /** @var array<string, array<string, array<string, ProjectFigures>>> $projects */
        $projects = [];
        /** @var array<string, array<string, array<string, int>>> $plannedWeeks Firm planned seconds by member, project and accuracy week */
        $plannedWeeks = [];
        foreach ($this->plannedRows($memberIds, $this->weekService->weekKey($rangeStart), $rangeEnd->format(WeekService::DATE_FORMAT)) as $row) {
            $member = $membersById[$row['member_id']];
            if (! $row['is_tentative'] && isset($accuracyWeeks[$row['week_key']])) {
                $plannedWeeks[$row['member_id']][$row['project_id']][$row['week_key']] = ($plannedWeeks[$row['member_id']][$row['project_id']][$row['week_key']] ?? 0) + $row['seconds'];
            }
            foreach ($this->splitWeekByMonth($member, $row['week_key'], $row['seconds']) as $monthKey => $seconds) {
                if (! isset($wantedMonths[$monthKey]) || $seconds === 0) {
                    continue;
                }
                $figures = $planned[$row['member_id']][$monthKey] ?? ['billable' => 0, 'internal' => 0, 'tentative' => 0, 'firm' => 0];
                $projectFigures = $projects[$row['member_id']][$monthKey][$row['project_id']] ?? $this->emptyProjectFigures();
                if ($row['is_tentative']) {
                    $figures['tentative'] += $seconds;
                    $projectFigures['tentative'] += $seconds;
                } else {
                    $figures['firm'] += $seconds;
                    $projectFigures['firm'] += $seconds;
                    if ($row['is_internal']) {
                        $figures['internal'] += $seconds;
                    } elseif ($row['is_billable']) {
                        $figures['billable'] += $seconds;
                    }
                }
                $planned[$row['member_id']][$monthKey] = $figures;
                $projects[$row['member_id']][$monthKey][$row['project_id']] = $projectFigures;
            }
        }

        /** @var array<string, array<string, ActualFigures>> $actual */
        $actual = [];
        /** @var array<string, array<string, array<string, int>>> $actualWeeks Tracked seconds by member, project and accuracy week */
        $actualWeeks = [];
        foreach ($this->actualRows($members, $rangeStart, $rangeEnd) as $row) {
            $memberId = $row['member_id'];
            $projectKey = $row['project_id'] ?? '';
            if ($row['project_id'] !== null && isset($accuracyWeeks[$row['week_key']])) {
                $actualWeeks[$memberId][$row['project_id']][$row['week_key']] = ($actualWeeks[$memberId][$row['project_id']][$row['week_key']] ?? 0) + $row['seconds'];
            }
            if (! isset($wantedMonths[$row['month_key']])) {
                continue;
            }
            $monthKey = $row['month_key'];
            $figures = $actual[$memberId][$monthKey] ?? ['billable' => 0, 'non_billable' => 0, 'internal' => 0, 'total' => 0, 'off_plan' => 0, 'rate_seconds' => 0, 'rated_billable_seconds' => 0];
            $projectFigures = $projects[$memberId][$monthKey][$projectKey] ?? $this->emptyProjectFigures();
            $figures['total'] += $row['seconds'];
            if ($row['project_id'] === null || ! isset($lines[$memberId][$row['project_id']])) {
                $figures['off_plan'] += $row['seconds'];
            }
            if ($row['category'] === self::CATEGORY_BILLABLE) {
                $figures['billable'] += $row['seconds'];
                $figures['rate_seconds'] += $row['rate_seconds'];
                $figures['rated_billable_seconds'] += $row['rated_seconds'];
                $projectFigures['billable'] += $row['seconds'];
            } elseif ($row['category'] === self::CATEGORY_NON_BILLABLE) {
                $figures['non_billable'] += $row['seconds'];
                $projectFigures['non_billable'] += $row['seconds'];
            } else {
                $figures['internal'] += $row['seconds'];
                $projectFigures['internal'] += $row['seconds'];
            }
            $actual[$memberId][$monthKey] = $figures;
            $projects[$memberId][$monthKey][$projectKey] = $projectFigures;
        }

        $contractBefore = $this->contractSecondsBefore($members, $monthKeys[0], $rangeStart);

        $people = [];
        foreach ($members as $member) {
            $memberId = $member->getKey();
            $target = $targets[$memberId] ?? new UtilizationTargetDto(null, null);
            $capSeconds = $member->contract_cap_period !== null ? $member->contract_cap_seconds : null;
            $capPeriod = $capSeconds !== null ? $member->contract_cap_period : null;
            $contractUsed = $contractBefore[$memberId] ?? 0;

            $months = [];
            foreach ($monthKeys as $monthKey) {
                $monthCapUsed = $this->capUsedInMonth(
                    $monthKey,
                    $currentMonth,
                    $actual[$memberId][$monthKey]['total'] ?? 0,
                    $planned[$memberId][$monthKey]['firm'] ?? 0,
                );
                $capUsed = null;
                if ($capPeriod === ContractCapPeriod::Month) {
                    $capUsed = $monthCapUsed;
                } elseif ($capPeriod === ContractCapPeriod::Contract) {
                    $contractUsed += $monthCapUsed;
                    $capUsed = $contractUsed;
                }
                $months[$monthKey] = $this->monthFigures(
                    $member,
                    $monthKey,
                    $currentMonth,
                    $capacities[$memberId][$monthKey] ?? 0,
                    $this->capacityToDate($monthKey, $currentMonth, $capacities[$memberId][$monthKey] ?? 0, $capacitiesToDate[$memberId][$monthKey] ?? 0),
                    $target->target,
                    $planned[$memberId][$monthKey] ?? ['billable' => 0, 'internal' => 0, 'tentative' => 0, 'firm' => 0],
                    $actual[$memberId][$monthKey] ?? ['billable' => 0, 'non_billable' => 0, 'internal' => 0, 'total' => 0, 'off_plan' => 0, 'rate_seconds' => 0, 'rated_billable_seconds' => 0],
                    $capSeconds,
                    $capUsed,
                    $withCosts,
                    $organization->utilization_amber_points,
                );
            }

            $people[$memberId] = new UtilizationPersonDto(
                memberId: $memberId,
                name: $member->user->name,
                jobTitle: $member->job_title,
                department: $member->department,
                employmentType: $member->employment_type->value,
                isPlaceholder: $member->user->is_placeholder,
                target: $target->target,
                targetSource: $target->source,
                contractCapSeconds: $capSeconds,
                contractCapPeriod: $capPeriod?->value,
                planAccuracy: $this->planAccuracy($plannedWeeks[$memberId] ?? [], $actualWeeks[$memberId] ?? []),
                months: $months,
            );
        }

        return ['people' => $people, 'projects' => $projects, 'lines' => $lines];
    }

    /**
     * @param  PlannedFigures  $planned
     * @param  ActualFigures  $actual
     */
    private function monthFigures(
        Member $member,
        string $monthKey,
        string $currentMonth,
        int $capacity,
        int $capacityToDate,
        ?int $target,
        array $planned,
        array $actual,
        ?int $capSeconds,
        ?int $capUsed,
        bool $withCosts,
        int $underTargetPoints = self::UNDER_TARGET_POINTS,
    ): UtilizationMonthDto {
        $isPast = $monthKey < $currentMonth;
        $isFuture = $monthKey > $currentMonth;

        $utilization = ($capacity > 0 && ! $isFuture) ? $this->percent($actual['billable'], $capacity) : null;
        $utilizationToDate = ($capacityToDate > 0 && ! $isFuture) ? $this->percent($actual['billable'], $capacityToDate) : null;
        $plannedUtilization = $capacity > 0 ? $this->percent($planned['billable'], $capacity) : null;
        $variance = null;
        $varianceToDate = null;
        if ($target !== null) {
            $compared = $isFuture ? $plannedUtilization : $utilization;
            $variance = $compared !== null ? $compared - $target : null;
            $varianceToDate = $utilizationToDate !== null ? $utilizationToDate - $target : null;
        }

        $flags = [];
        if ($isPast && $target !== null && $utilization !== null && $utilization < $target - $underTargetPoints) {
            $flags[] = self::FLAG_UNDER_TARGET;
        }
        if (! $isFuture && $actual['total'] > 0 && $actual['total'] > $capacity) {
            $flags[] = self::FLAG_OVER_CAPACITY;
        }
        if (! $isFuture && $actual['total'] > 0 && $actual['off_plan'] * 100 > $actual['total'] * self::OFF_PLAN_PERCENT) {
            $flags[] = self::FLAG_OFF_PLAN;
        }
        if (! $isPast && $target !== null && $plannedUtilization !== null && $plannedUtilization < $target - self::BENCH_POINTS) {
            $flags[] = self::FLAG_BENCH;
        }
        if ($capSeconds !== null && $capUsed !== null) {
            if ($capUsed > $capSeconds) {
                $flags[] = self::FLAG_CAP_OVER;
            } elseif ($capSeconds > 0 && $capUsed * 100 >= $capSeconds * self::CAP_NEAR_PERCENT) {
                $flags[] = self::FLAG_CAP_NEAR;
            }
        }

        $money = null;
        if ($withCosts) {
            $revenue = 0;
            if ($actual['billable'] > 0) {
                $revenue = $actual['rated_billable_seconds'] > 0 ? (int) round($actual['rate_seconds'] / 3600) : null;
            }
            $cost = $member->cost_rate !== null ? (int) round($actual['total'] * $member->cost_rate / 3600) : null;
            $money = new UtilizationMoneyDto(
                revenue: $revenue,
                cost: $cost,
                margin: $revenue !== null && $cost !== null ? $revenue - $cost : null,
            );
        }

        return new UtilizationMonthDto(
            capacitySeconds: $capacity,
            targetSeconds: $target !== null ? intdiv($capacity * $target, 100) : null,
            plannedBillableSeconds: $planned['billable'],
            plannedInternalSeconds: $planned['internal'],
            plannedTentativeSeconds: $planned['tentative'],
            actualBillableSeconds: $actual['billable'],
            actualNonBillableSeconds: $actual['non_billable'],
            actualInternalSeconds: $actual['internal'],
            utilization: $utilization,
            plannedUtilization: $plannedUtilization,
            variance: $variance,
            contractCapUsedSeconds: $capUsed,
            flags: $flags,
            money: $money,
            capacityToDateSeconds: $capacityToDate,
            utilizationToDate: $utilizationToDate,
            varianceToDate: $varianceToDate,
        );
    }

    /**
     * A8: capacity of the days up to and including today. Past months are over (the whole capacity), future months
     * have not started (0), the current month counts its days up to today.
     */
    private function capacityToDate(string $monthKey, string $currentMonth, int $capacity, int $currentMonthCapacityToDate): int
    {
        if ($monthKey < $currentMonth) {
            return $capacity;
        }
        if ($monthKey > $currentMonth) {
            return 0;
        }

        return $currentMonthCapacityToDate;
    }

    /**
     * Part of a contract cap used in a month: tracked time in past months, firm planned time in future months, and the
     * larger of both in the current month.
     */
    private function capUsedInMonth(string $monthKey, string $currentMonth, int $trackedSeconds, int $plannedFirmSeconds): int
    {
        if ($monthKey < $currentMonth) {
            return $trackedSeconds;
        }
        if ($monthKey > $currentMonth) {
            return $plannedFirmSeconds;
        }

        return max($trackedSeconds, $plannedFirmSeconds);
    }

    /**
     * Plan accuracy (U-D8): 1 − Σ|actual − planned| ÷ Σ planned over every (project, week) where either is not zero,
     * at least 0, in percent. Null when nothing was planned.
     *
     * @param  array<string, array<string, int>>  $plannedWeeks  Firm planned seconds by project and week
     * @param  array<string, array<string, int>>  $actualWeeks  Tracked seconds by project and week
     */
    private function planAccuracy(array $plannedWeeks, array $actualWeeks): ?int
    {
        $error = 0;
        $plannedTotal = 0;
        $projectIds = array_unique([...array_keys($plannedWeeks), ...array_keys($actualWeeks)]);
        foreach ($projectIds as $projectId) {
            $weekKeys = array_unique([...array_keys($plannedWeeks[$projectId] ?? []), ...array_keys($actualWeeks[$projectId] ?? [])]);
            foreach ($weekKeys as $weekKey) {
                $plannedSeconds = $plannedWeeks[$projectId][$weekKey] ?? 0;
                $actualSeconds = $actualWeeks[$projectId][$weekKey] ?? 0;
                $error += abs($actualSeconds - $plannedSeconds);
                $plannedTotal += $plannedSeconds;
            }
        }
        if ($plannedTotal === 0) {
            return null;
        }

        return max(0, (int) round((1 - $error / $plannedTotal) * 100));
    }

    /**
     * Totals per month over the people: sums, utilization = Σ billable ÷ Σ capacity, variance against the blended
     * target (Σ target seconds ÷ Σ capacity of the people with a target). No flags.
     *
     * @param  list<UtilizationPersonDto>  $people
     * @param  list<string>  $monthKeys
     * @return array<string, UtilizationMonthDto>
     */
    private function totals(array $people, array $monthKeys, string $currentMonth, bool $withCosts): array
    {
        $totals = [];
        foreach ($monthKeys as $monthKey) {
            $capacity = 0;
            $capacityToDate = 0;
            $targetCapacity = 0;
            $targetSeconds = null;
            $plannedBillable = 0;
            $plannedInternal = 0;
            $plannedTentative = 0;
            $actualBillable = 0;
            $actualNonBillable = 0;
            $actualInternal = 0;
            $capUsed = null;
            $revenues = [];
            $costs = [];
            foreach ($people as $person) {
                $month = $person->months[$monthKey];
                $capacity += $month->capacitySeconds;
                $capacityToDate += $month->capacityToDateSeconds;
                if ($month->targetSeconds !== null) {
                    $targetSeconds = ($targetSeconds ?? 0) + $month->targetSeconds;
                    $targetCapacity += $month->capacitySeconds;
                }
                $plannedBillable += $month->plannedBillableSeconds;
                $plannedInternal += $month->plannedInternalSeconds;
                $plannedTentative += $month->plannedTentativeSeconds;
                $actualBillable += $month->actualBillableSeconds;
                $actualNonBillable += $month->actualNonBillableSeconds;
                $actualInternal += $month->actualInternalSeconds;
                if ($month->contractCapUsedSeconds !== null) {
                    $capUsed = ($capUsed ?? 0) + $month->contractCapUsedSeconds;
                }
                if ($month->money !== null) {
                    $revenues[] = $month->money->revenue;
                    $costs[] = $month->money->cost;
                }
            }

            $isFuture = $monthKey > $currentMonth;
            $utilization = ($capacity > 0 && ! $isFuture) ? $this->percent($actualBillable, $capacity) : null;
            $utilizationToDate = ($capacityToDate > 0 && ! $isFuture) ? $this->percent($actualBillable, $capacityToDate) : null;
            $plannedUtilization = $capacity > 0 ? $this->percent($plannedBillable, $capacity) : null;
            $variance = null;
            $varianceToDate = null;
            if ($targetSeconds !== null && $targetCapacity > 0) {
                $blendedTarget = $this->percent($targetSeconds, $targetCapacity);
                $compared = $isFuture ? $plannedUtilization : $utilization;
                $variance = $compared !== null ? $compared - $blendedTarget : null;
                $varianceToDate = $utilizationToDate !== null ? $utilizationToDate - $blendedTarget : null;
            }

            $money = null;
            if ($withCosts) {
                $revenue = $this->sumOfKnown($revenues);
                $cost = $this->sumOfKnown($costs);
                $money = new UtilizationMoneyDto(
                    revenue: $revenue,
                    cost: $cost,
                    margin: $revenue !== null && $cost !== null ? $revenue - $cost : null,
                );
            }

            $totals[$monthKey] = new UtilizationMonthDto(
                capacitySeconds: $capacity,
                targetSeconds: $targetSeconds,
                plannedBillableSeconds: $plannedBillable,
                plannedInternalSeconds: $plannedInternal,
                plannedTentativeSeconds: $plannedTentative,
                actualBillableSeconds: $actualBillable,
                actualNonBillableSeconds: $actualNonBillable,
                actualInternalSeconds: $actualInternal,
                utilization: $utilization,
                plannedUtilization: $plannedUtilization,
                variance: $variance,
                contractCapUsedSeconds: $capUsed,
                flags: [],
                money: $money,
                capacityToDateSeconds: $capacityToDate,
                utilizationToDate: $utilizationToDate,
                varianceToDate: $varianceToDate,
            );
        }

        return $totals;
    }

    /**
     * Sum of the known values, null if every value is unknown (0 without values).
     *
     * @param  list<int|null>  $values
     */
    private function sumOfKnown(array $values): ?int
    {
        if (count($values) === 0) {
            return 0;
        }
        $sum = null;
        foreach ($values as $value) {
            if ($value !== null) {
                $sum = ($sum ?? 0) + $value;
            }
        }

        return $sum;
    }

    private function percent(int $part, int $whole): int
    {
        return (int) round($part * 100 / $whole);
    }

    /**
     * Splits the planned seconds of an ISO week over the months its days are in, by the working days of the member in
     * each month (U-D7, leave is not taken into account). A member without working days in the week is split by days.
     * The last month gets the remainder, so the sum is exact.
     *
     * @return array<string, int> Keyed by month (Y-m)
     */
    private function splitWeekByMonth(Member $member, string $weekKey, int $seconds): array
    {
        $monday = Carbon::parse($weekKey, 'UTC');
        $sunday = $monday->copy()->addDays(6);
        if ($monday->format('Y-m') === $sunday->format('Y-m')) {
            return [$monday->format('Y-m') => $seconds];
        }

        $workingDays = [];
        foreach ($member->effectiveWorkingDays() as $weekday) {
            $workingDays[$weekday->carbonWeekDay() === 0 ? 7 : $weekday->carbonWeekDay()] = true;
        }
        $daysByMonth = [];
        $allDaysByMonth = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $monday->copy()->addDays($i);
            $monthKey = $day->format('Y-m');
            $allDaysByMonth[$monthKey] = ($allDaysByMonth[$monthKey] ?? 0) + 1;
            $daysByMonth[$monthKey] = ($daysByMonth[$monthKey] ?? 0) + (isset($workingDays[$day->dayOfWeekIso]) ? 1 : 0);
        }
        if (array_sum($daysByMonth) === 0) {
            $daysByMonth = $allDaysByMonth;
        }
        $totalDays = array_sum($daysByMonth);

        $split = [];
        $assigned = 0;
        $monthKeys = array_keys($daysByMonth);
        $lastMonthKey = $monthKeys[count($monthKeys) - 1];
        foreach ($daysByMonth as $monthKey => $days) {
            if ($monthKey === $lastMonthKey) {
                $split[$monthKey] = $seconds - $assigned;

                continue;
            }
            $part = intdiv($seconds * $days, $totalDays);
            $split[$monthKey] = $part;
            $assigned += $part;
        }

        return $split;
    }

    /**
     * Projects on which the members have a plan line, whatever the weeks.
     *
     * @param  list<string>  $memberIds
     * @return array<string, array<string, true>> Keyed by member ID, then by project ID
     */
    private function planLines(array $memberIds): array
    {
        $rows = DB::table('project_allocations')
            ->whereIn('member_id', $memberIds)
            ->select(['member_id', 'project_id'])
            ->distinct()
            ->get();

        $lines = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, project_id: string} $row */
            $lines[$row->member_id][$row->project_id] = true;
        }

        return $lines;
    }

    /**
     * Planned seconds of the members per project and week, for the weeks from the first monday to the last day.
     *
     * @param  list<string>  $memberIds
     * @return list<array{member_id: string, project_id: string, week_key: string, seconds: int, is_tentative: bool, is_billable: bool, is_internal: bool}>
     */
    private function plannedRows(array $memberIds, string $firstWeek, string $lastDay): array
    {
        $rows = DB::table('allocation_weeks')
            ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
            ->join('projects', 'projects.id', '=', 'project_allocations.project_id')
            ->whereIn('project_allocations.member_id', $memberIds)
            ->where('allocation_weeks.week_start', '>=', $firstWeek)
            ->where('allocation_weeks.week_start', '<=', $lastDay)
            ->where('allocation_weeks.seconds', '>', 0)
            ->selectRaw(
                'project_allocations.member_id as member_id,'.
                ' project_allocations.project_id as project_id,'.
                ' to_char(allocation_weeks.week_start, \'YYYY-MM-DD\') as week_key,'.
                ' allocation_weeks.seconds as seconds,'.
                ' (project_allocations.is_tentative or projects.plan_status = ?) as is_tentative,'.
                ' projects.is_billable as is_billable,'.
                ' projects.is_internal as is_internal',
                [PlanStatus::Estimate->value]
            )
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, project_id: string, week_key: string, seconds: int|string, is_tentative: mixed, is_billable: mixed, is_internal: mixed} $row */
            $result[] = [
                'member_id' => $row->member_id,
                'project_id' => $row->project_id,
                'week_key' => $row->week_key,
                'seconds' => (int) $row->seconds,
                'is_tentative' => $this->toBool($row->is_tentative),
                'is_billable' => $this->toBool($row->is_billable),
                'is_internal' => $this->toBool($row->is_internal),
            ];
        }

        return $result;
    }

    /**
     * Tracked seconds of the members per project, month, ISO week and category (billable, non-billable, internal; U-D2),
     * in one query. Months and weeks are local to the member's user. Also returns seconds × billable rate and the
     * seconds that have a billable rate, for the revenue.
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @return list<array{member_id: string, project_id: string|null, month_key: string, week_key: string, category: string, seconds: int, rate_seconds: int, rated_seconds: int}>
     */
    private function actualRows(Collection $members, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        [$valuesSql, $valuesBindings] = $this->memberTimezoneValues($members);
        $now = Carbon::now('UTC')->toDateTimeString();
        $local = '((time_entries.start AT TIME ZONE \'UTC\' AT TIME ZONE member_timezones.timezone) + make_interval(secs => member_timezones.shift))';
        $duration = 'extract(epoch from (coalesce(time_entries."end", CAST(? AS timestamp)) - time_entries.start))';

        $sql = 'select time_entries.member_id as member_id,'.
            ' time_entries.project_id as project_id,'.
            ' to_char('.$local.', \'YYYY-MM\') as month_key,'.
            ' to_char(date_trunc(\'week\', '.$local.'), \'YYYY-MM-DD\') as week_key,'.
            ' case when time_entries.project_id is null or coalesce(projects.is_internal, false) or coalesce(tasks.is_internal, false)'.
            ' then \''.self::CATEGORY_INTERNAL.'\''.
            ' when time_entries.billable then \''.self::CATEGORY_BILLABLE.'\''.
            ' else \''.self::CATEGORY_NON_BILLABLE.'\' end as category,'.
            ' round(sum('.$duration.')) as seconds,'.
            ' round(sum('.$duration.' * coalesce(time_entries.billable_rate, 0))) as rate_seconds,'.
            ' round(sum(case when time_entries.billable_rate is null then 0 else '.$duration.' end)) as rated_seconds'.
            ' from time_entries'.
            ' join (values '.$valuesSql.') as member_timezones(member_id, timezone, shift, available_from, is_contract) on member_timezones.member_id = time_entries.member_id'.
            ' left join projects on projects.id = time_entries.project_id'.
            ' left join tasks on tasks.id = time_entries.task_id'.
            ' where time_entries.start >= CAST(? AS timestamp) and time_entries.start < CAST(? AS timestamp)'.
            ' and time_entries.type <> ?'.
            ' group by time_entries.member_id, time_entries.project_id, month_key, week_key, category';

        // Every timezone is within one day of UTC. The end also covers the full last week (plan accuracy).
        $bindings = [
            $now,
            $now,
            $now,
            ...$valuesBindings,
            $rangeStart->copy()->subDay()->toDateTimeString(),
            $rangeEnd->copy()->addDays(8)->toDateTimeString(),
            TimeEntryType::Break->value,
        ];

        $result = [];
        foreach (DB::select($sql, $bindings) as $row) {
            /** @var object{member_id: string, project_id: string|null, month_key: string, week_key: string, category: string, seconds: int|string|float|null, rate_seconds: int|string|float|null, rated_seconds: int|string|float|null} $row */
            $result[] = [
                'member_id' => $row->member_id,
                'project_id' => $row->project_id,
                'month_key' => $row->month_key,
                'week_key' => $row->week_key,
                'category' => $row->category,
                'seconds' => (int) $row->seconds,
                'rate_seconds' => (int) $row->rate_seconds,
                'rated_seconds' => (int) $row->rated_seconds,
            ];
        }

        return $result;
    }

    /**
     * Tracked seconds before the first month of the range, from the start of the availability window, of the members
     * with a contract cap for the whole contract. One query, for every member list.
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @return array<string, int> Keyed by member ID
     */
    private function contractSecondsBefore(Collection $members, string $firstMonthKey, Carbon $rangeStart): array
    {
        [$valuesSql, $valuesBindings] = $this->memberTimezoneValues($members);
        $local = '((time_entries.start AT TIME ZONE \'UTC\' AT TIME ZONE member_timezones.timezone) + make_interval(secs => member_timezones.shift))';

        $sql = 'select time_entries.member_id as member_id,'.
            ' round(sum(extract(epoch from (coalesce(time_entries."end", CAST(? AS timestamp)) - time_entries.start)))) as seconds'.
            ' from time_entries'.
            ' join (values '.$valuesSql.') as member_timezones(member_id, timezone, shift, available_from, is_contract) on member_timezones.member_id = time_entries.member_id'.
            ' where member_timezones.is_contract'.
            ' and time_entries.start < CAST(? AS timestamp)'.
            ' and to_char('.$local.', \'YYYY-MM\') < ?'.
            ' and (member_timezones.available_from is null or CAST('.$local.' AS date) >= member_timezones.available_from)'.
            ' and time_entries.type <> ?'.
            ' group by time_entries.member_id';

        $bindings = [
            Carbon::now('UTC')->toDateTimeString(),
            ...$valuesBindings,
            $rangeStart->copy()->addDay()->toDateTimeString(),
            $firstMonthKey,
            TimeEntryType::Break->value,
        ];

        $result = [];
        foreach (DB::select($sql, $bindings) as $row) {
            /** @var object{member_id: string, seconds: int|string|float|null} $row */
            $result[$row->member_id] = (int) $row->seconds;
        }

        return $result;
    }

    /**
     * A VALUES list with the timezone of each member's user (see LoadService), the start of their availability window,
     * and whether they have a contract cap for the whole contract.
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @return array{0: string, 1: list<mixed>}
     */
    private function memberTimezoneValues(Collection $members): array
    {
        $values = [];
        $bindings = [];
        foreach ($members as $member) {
            $timezone = $this->timezoneService->getTimezoneFromUser($member->user);
            $name = $timezone->getName();
            // Offset timezones like "+01:00" are applied as a shift, see TimezoneService::getLocalDateTimeSqlExpression
            $isOffset = preg_match('/^[+\-]\d/', $name) === 1;
            $values[] = '(CAST(? AS uuid), CAST(? AS text), CAST(? AS integer), CAST(? AS date), CAST(? AS boolean))';
            $bindings[] = $member->getKey();
            $bindings[] = $isOffset ? 'UTC' : $name;
            $bindings[] = $isOffset ? $this->timezoneService->getShiftFromUtc($timezone) : 0;
            $bindings[] = $member->available_from?->format(WeekService::DATE_FORMAT);
            $bindings[] = $member->contract_cap_seconds !== null && $member->contract_cap_period === ContractCapPeriod::Contract ? 'true' : 'false';
        }

        return [implode(', ', $values), $bindings];
    }

    /**
     * @return ProjectFigures
     */
    private function emptyProjectFigures(): array
    {
        return ['firm' => 0, 'tentative' => 0, 'billable' => 0, 'non_billable' => 0, 'internal' => 0];
    }

    private function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
