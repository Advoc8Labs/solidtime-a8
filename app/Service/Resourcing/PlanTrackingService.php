<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\PlanAttentionType;
use App\Enums\PlanStatus;
use App\Enums\PlanTrackingCompare;
use App\Enums\PlanTrackingStatus;
use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Dto\Resourcing\PlanTrackingDto;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tracking of a project's plan (BUILD_PLAN §4 and §6): planned against actual time per week and per person,
 * KPIs, the status sentence and the "Needs attention" list with a one-click fix per item.
 *
 * - The plan that is compared with is the latest version, the baseline (version 0) or the live plan. A missing
 *   version falls back to the live plan. KPIs, the weekly series and the per-person rows use that plan.
 * - The attention list is always worked out from the **live** plan, because its fixes change the live lines.
 * - Actual time is all time of a member on the project (D5), grouped by ISO week in the timezone of the member's user,
 *   without break entries; a running entry counts until now (see LoadService).
 * - "To date" means every week up to and including the week of today. The current week counts in full, it is not
 *   pro-rated by the working days that passed.
 *
 * The number of queries does not depend on the number of lines, people or weeks.
 *
 * @phpstan-import-type TrackingKpis from PlanTrackingDto
 * @phpstan-import-type TrackingWeek from PlanTrackingDto
 * @phpstan-import-type TrackingAttentionItem from PlanTrackingDto
 * @phpstan-import-type TrackingPerson from PlanTrackingDto
 * @phpstan-import-type TrackingMoney from PlanTrackingDto
 *
 * @phpstan-type PlanSourceLine array{
 *     allocation_id: string|null,
 *     member_id: string|null,
 *     role_label: string|null,
 *     weeks: array<string, int>,
 * }
 */
class PlanTrackingService
{
    /** Most weeks in the weekly series (5 years); a longer range keeps its last weeks */
    public const int MAX_WEEKS = 260;

    /** "Behind" below this share of the plan to date, "Ahead" above its counterpart */
    private const float BEHIND_RATIO = 0.85;

    private const float AHEAD_RATIO = 1.15;

    /** A finished week is under-burned when its actual time is below this share of its plan */
    private const float UNDER_BURN_RATIO = 0.5;

    /** Consecutive under-burned finished weeks that make an attention item */
    private const int UNDER_BURN_MIN_WEEKS = 2;

    /** A role line needs a person when it has hours within this many days from today */
    private const int UNASSIGNED_ROLE_DAYS = 14;

    /** Weeks after the end of the live plan in which a fix can move hours */
    private const int FIX_HORIZON_EXTRA_WEEKS = 12;

    /** Most weeks after the current week in which a fix can move hours */
    private const int FIX_HORIZON_MAX_WEEKS = 104;

    public function __construct(
        private readonly WeekService $weekService,
        private readonly CapacityService $capacityService,
        private readonly LoadService $loadService,
        private readonly AllocationService $allocationService,
    ) {}

    /**
     * @param  CarbonInterface  $today  The current day, in the timezone of the viewer
     * @param  bool  $withCosts  Whether the money figures are worked out (resourcing:view-costs)
     */
    public function track(Project $project, PlanTrackingCompare $compare, CarbonInterface $today, bool $withCosts = false): PlanTrackingDto
    {
        $todayKey = Carbon::instance($today)->format(WeekService::DATE_FORMAT);
        $currentWeek = $this->weekService->weekKey(Carbon::parse($todayKey, 'UTC'));

        // Plan versions: the baseline and the latest version, in one query
        [$baselineVersion, $latestVersion] = $this->versions($project);
        $comparedTo = $compare;
        $version = match ($compare) {
            PlanTrackingCompare::Latest => $latestVersion,
            PlanTrackingCompare::Baseline => $baselineVersion,
            PlanTrackingCompare::Live => null,
        };
        if ($version === null) {
            $comparedTo = PlanTrackingCompare::Live;
        }

        $liveAllocations = $this->liveAllocations($project);
        $liveLines = $this->linesFromLive($liveAllocations);
        $compareLines = $version !== null ? $this->linesFromSnapshot($version) : $liveLines;
        $baselineLines = $baselineVersion !== null ? $this->linesFromSnapshot($baselineVersion) : null;

        // Who logged time on the project, and when (one query)
        $entryRanges = $this->timeEntryRanges($project);

        // Members of every line and everyone who logged time on the project
        $members = $this->members($project, $liveAllocations, [...$compareLines, ...($baselineLines ?? [])], array_keys($entryRanges));

        // Actual time per member per week (one query), over every week that is planned, in the window or has time
        $actualWeekKeys = $this->actualWeekKeys($project, [...$liveLines, ...$compareLines, ...($baselineLines ?? [])], $entryRanges);
        $loggingMembers = [];
        foreach (array_keys($entryRanges) as $memberId) {
            if (isset($members[$memberId])) {
                $loggingMembers[] = $members[$memberId];
            }
        }
        $actuals = count($actualWeekKeys) === 0 ? [] : $this->loadService->actualSecondsOnProject($project, $loggingMembers, $actualWeekKeys);

        $weeks = $this->series($project, $compareLines, $baselineLines, $actuals);
        $kpis = $this->kpis($compareLines, $actuals, $currentWeek);
        $attention = $this->attention($project, $liveAllocations, $actuals, $members, $currentWeek, $todayKey);
        [$status, $sentence] = $this->status($project, $kpis, $todayKey, count($attention));

        $billRates = [];
        if ($withCosts) {
            $organization = $project->organization;
            $billRates = $this->allocationService->billRatesOfMembers($organization, $project, $members);
        }
        $people = $this->people($compareLines, $liveAllocations, $actuals, $members, $currentWeek, $withCosts, $billRates);
        $money = $withCosts ? $this->money($people) : null;

        return new PlanTrackingDto(
            $compare,
            $comparedTo,
            $version,
            $baselineVersion !== null,
            $currentWeek,
            $kpis,
            $status,
            $sentence,
            $weeks,
            $attention,
            $people,
            $money,
        );
    }

    /**
     * The baseline (number 0) and the latest version (highest number) of the project, with one query.
     *
     * @return array{0: PlanVersion|null, 1: PlanVersion|null}
     */
    private function versions(Project $project): array
    {
        $versions = PlanVersion::query()
            ->whereBelongsTo($project, 'project')
            ->where(function (Builder $query) use ($project): void {
                $query->where('number', '=', 0)
                    ->orWhere('number', '=', function (QueryBuilder $subQuery) use ($project): void {
                        $subQuery->selectRaw('max(number)')
                            ->from('plan_versions')
                            ->where('project_id', '=', $project->getKey());
                    });
            })
            ->orderBy('number')
            ->get();

        $baseline = null;
        $latest = null;
        foreach ($versions as $version) {
            if ($version->number === 0) {
                $baseline = $version;
            }
            if ($latest === null || $version->number > $latest->number) {
                $latest = $version;
            }
        }

        return [$baseline, $latest];
    }

    /**
     * @return Collection<int, ProjectAllocation>
     */
    private function liveAllocations(Project $project): Collection
    {
        $lines = ProjectAllocation::query()
            ->whereBelongsTo($project, 'project')
            ->with(['weeks', 'member.user'])
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        foreach ($lines as $line) {
            $line->setRelation('project', $project);
        }

        return $lines;
    }

    /**
     * @param  Collection<int, ProjectAllocation>  $allocations
     * @return list<PlanSourceLine>
     */
    private function linesFromLive(Collection $allocations): array
    {
        $lines = [];
        foreach ($allocations as $allocation) {
            $weeks = [];
            foreach ($allocation->weeks as $week) {
                if ($week->seconds > 0) {
                    $weeks[$week->week_start->format(WeekService::DATE_FORMAT)] = $week->seconds;
                }
            }
            ksort($weeks);
            $lines[] = [
                'allocation_id' => $allocation->getKey(),
                'member_id' => $allocation->member_id,
                'role_label' => $allocation->role_label,
                'weeks' => $weeks,
            ];
        }

        return $lines;
    }

    /**
     * Lines of a version snapshot. Weeks may be a map {Y-m-d: seconds} or a list of {week_start, seconds}.
     *
     * @return list<PlanSourceLine>
     */
    public function linesFromSnapshot(PlanVersion $version): array
    {
        $lines = [];
        // Read the raw attribute: snapshots are written by PlanVersionService, so check every value
        $snapshot = $version->getAttribute('snapshot');
        if (! is_array($snapshot)) {
            return [];
        }
        foreach ($snapshot as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $allocationId = $entry['id'] ?? $entry['allocation_id'] ?? null;
            $memberId = $entry['member_id'] ?? null;
            $roleLabel = $entry['role_label'] ?? null;
            $weeks = [];
            $rawWeeks = $entry['weeks'] ?? [];
            if (is_array($rawWeeks)) {
                foreach ($rawWeeks as $key => $value) {
                    if (is_array($value)) {
                        $weekStart = $value['week_start'] ?? null;
                        $seconds = $value['seconds'] ?? null;
                    } else {
                        $weekStart = $key;
                        $seconds = $value;
                    }
                    if (! is_string($weekStart) || ! is_numeric($seconds) || (int) $seconds <= 0) {
                        continue;
                    }
                    $weekKey = $this->weekService->weekKey(Carbon::parse(substr($weekStart, 0, 10), 'UTC'));
                    $weeks[$weekKey] = ($weeks[$weekKey] ?? 0) + (int) $seconds;
                }
            }
            ksort($weeks);
            $lines[] = [
                'allocation_id' => is_string($allocationId) ? $allocationId : null,
                'member_id' => is_string($memberId) ? $memberId : null,
                'role_label' => is_string($roleLabel) ? $roleLabel : null,
                'weeks' => $weeks,
            ];
        }

        return $lines;
    }

    /**
     * First and last start of a time entry on the project per member (break entries excluded), in UTC.
     *
     * @return array<string, array{first: Carbon, last: Carbon}> Keyed by member ID
     */
    private function timeEntryRanges(Project $project): array
    {
        $rows = DB::table('time_entries')
            ->where('project_id', '=', $project->getKey())
            ->where('type', '<>', TimeEntryType::Break->value)
            ->groupBy('member_id')
            ->selectRaw('member_id, min(start) as first_start, max(start) as last_start')
            ->get();

        $ranges = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, first_start: string, last_start: string} $row */
            $ranges[$row->member_id] = [
                'first' => Carbon::parse($row->first_start, 'UTC'),
                'last' => Carbon::parse($row->last_start, 'UTC'),
            ];
        }

        return $ranges;
    }

    /**
     * Members of the live lines (already loaded), of the snapshot lines and of everyone who logged time,
     * with their users. Members that are not loaded yet are loaded with one query (plus one for their users).
     *
     * @param  Collection<int, ProjectAllocation>  $liveAllocations
     * @param  list<PlanSourceLine>  $otherLines
     * @param  list<string>  $loggingMemberIds
     * @return array<string, Member> Keyed by member ID
     */
    private function members(Project $project, Collection $liveAllocations, array $otherLines, array $loggingMemberIds): array
    {
        $members = [];
        foreach ($liveAllocations as $allocation) {
            if ($allocation->member !== null) {
                $members[$allocation->member->getKey()] = $allocation->member;
            }
        }
        $missing = [];
        foreach ($otherLines as $line) {
            if ($line['member_id'] !== null && ! isset($members[$line['member_id']])) {
                $missing[$line['member_id']] = true;
            }
        }
        foreach ($loggingMemberIds as $memberId) {
            if (! isset($members[$memberId])) {
                $missing[$memberId] = true;
            }
        }
        if (count($missing) > 0) {
            $loaded = Member::query()
                ->where('organization_id', '=', $project->organization_id)
                ->whereIn('id', array_keys($missing))
                ->with('user')
                ->get();
            foreach ($loaded as $member) {
                $members[$member->getKey()] = $member;
            }
        }

        return $members;
    }

    /**
     * Weeks that can have actual time: from the earliest to the latest of the project window, the planned weeks
     * and the time entries (one day of margin for the timezones), at most MAX_WEEKS (the last ones).
     *
     * @param  list<PlanSourceLine>  $lines
     * @param  array<string, array{first: Carbon, last: Carbon}>  $entryRanges
     * @return list<string>
     */
    private function actualWeekKeys(Project $project, array $lines, array $entryRanges): array
    {
        $dates = $this->windowAndPlanDates($project, $lines);
        foreach ($entryRanges as $range) {
            $dates[] = $range['first']->copy()->subDay()->format(WeekService::DATE_FORMAT);
            $dates[] = $range['last']->copy()->addDay()->format(WeekService::DATE_FORMAT);
        }

        return $this->weekKeysOfDates($dates);
    }

    /**
     * Dates (Y-m-d) of the project window and of every planned week.
     *
     * @param  list<PlanSourceLine>  $lines
     * @return list<string>
     */
    private function windowAndPlanDates(Project $project, array $lines): array
    {
        $dates = [];
        if ($project->starts_on !== null) {
            $dates[] = $project->starts_on->format(WeekService::DATE_FORMAT);
        }
        if ($project->ends_on !== null) {
            $dates[] = $project->ends_on->format(WeekService::DATE_FORMAT);
        }
        foreach ($lines as $line) {
            $first = array_key_first($line['weeks']);
            $last = array_key_last($line['weeks']);
            if ($first !== null && $last !== null) {
                $dates[] = $first;
                $dates[] = $last;
            }
        }

        return $dates;
    }

    /**
     * All weeks from the earliest to the latest date, at most MAX_WEEKS (the last ones).
     *
     * @param  list<string>  $dates  Y-m-d
     * @return list<string>
     */
    private function weekKeysOfDates(array $dates): array
    {
        if (count($dates) === 0) {
            return [];
        }
        sort($dates);
        $weekKeys = $this->weekService->weekKeysBetween(Carbon::parse($dates[0], 'UTC'), Carbon::parse($dates[count($dates) - 1], 'UTC'));

        return array_slice($weekKeys, -self::MAX_WEEKS);
    }

    /**
     * Weekly series over the project window, the planned weeks of the compared plan and the weeks with actual time.
     *
     * @param  list<PlanSourceLine>  $compareLines
     * @param  list<PlanSourceLine>|null  $baselineLines
     * @param  array<string, array<string, int>>  $actuals
     * @return list<TrackingWeek>
     */
    private function series(Project $project, array $compareLines, ?array $baselineLines, array $actuals): array
    {
        $planned = $this->sumByWeek($compareLines);
        $baseline = $baselineLines !== null ? $this->sumByWeek($baselineLines) : null;
        $actualByWeek = [];
        foreach ($actuals as $weeks) {
            foreach ($weeks as $weekKey => $seconds) {
                $actualByWeek[$weekKey] = ($actualByWeek[$weekKey] ?? 0) + $seconds;
            }
        }

        $dates = $this->windowAndPlanDates($project, $compareLines);
        foreach ($actualByWeek as $weekKey => $seconds) {
            if ($seconds > 0) {
                $dates[] = $weekKey;
            }
        }

        $series = [];
        foreach ($this->weekKeysOfDates($dates) as $weekKey) {
            $week = [
                'week_start' => $weekKey,
                'planned_seconds' => $planned[$weekKey] ?? 0,
                'actual_seconds' => $actualByWeek[$weekKey] ?? 0,
            ];
            if ($baseline !== null) {
                $week['baseline_seconds'] = $baseline[$weekKey] ?? 0;
            }
            $series[] = $week;
        }

        return $series;
    }

    /**
     * @param  list<PlanSourceLine>  $lines
     * @return array<string, int> Planned seconds per week key
     */
    private function sumByWeek(array $lines): array
    {
        $sums = [];
        foreach ($lines as $line) {
            foreach ($line['weeks'] as $weekKey => $seconds) {
                $sums[$weekKey] = ($sums[$weekKey] ?? 0) + $seconds;
            }
        }

        return $sums;
    }

    /**
     * KPIs of the compared plan:
     * - plan to date: planned seconds in the weeks up to and including the current week
     * - actual to date: actual seconds in the weeks up to and including the current week
     * - remaining: total plan minus actual to date (negative when over budget)
     * - projected finish: actual to date plus the plan of the weeks after the current week
     *
     * @param  list<PlanSourceLine>  $lines
     * @param  array<string, array<string, int>>  $actuals
     * @return TrackingKpis
     */
    private function kpis(array $lines, array $actuals, string $currentWeek): array
    {
        $total = 0;
        $toDate = 0;
        foreach ($lines as $line) {
            foreach ($line['weeks'] as $weekKey => $seconds) {
                $total += $seconds;
                if ($weekKey <= $currentWeek) {
                    $toDate += $seconds;
                }
            }
        }
        $actualToDate = 0;
        foreach ($actuals as $weeks) {
            $actualToDate += $this->sumToDate($weeks, $currentWeek);
        }

        return [
            'plan_to_date_seconds' => $toDate,
            'actual_to_date_seconds' => $actualToDate,
            'total_plan_seconds' => $total,
            'remaining_seconds' => $total - $actualToDate,
            'projected_finish_seconds' => $actualToDate + ($total - $toDate),
        ];
    }

    /**
     * @param  array<string, int>  $weeks
     */
    private function sumToDate(array $weeks, string $currentWeek): int
    {
        $sum = 0;
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey <= $currentWeek) {
                $sum += $seconds;
            }
        }

        return $sum;
    }

    /**
     * Status of the project and its sentence (§6), checked in this order: not started, over budget, behind, ahead,
     * on track. "· N things need attention" is appended when the attention list is not empty.
     *
     * @param  TrackingKpis  $kpis
     * @return array{0: PlanTrackingStatus, 1: string}
     */
    private function status(Project $project, array $kpis, string $todayKey, int $attentionCount): array
    {
        $actual = $kpis['actual_to_date_seconds'];
        $total = $kpis['total_plan_seconds'];
        $toDate = $kpis['plan_to_date_seconds'];
        $startsOn = $project->starts_on?->format(WeekService::DATE_FORMAT);

        if (($startsOn !== null && $todayKey < $startsOn) || $actual === 0) {
            $status = PlanTrackingStatus::NotStarted;
            $sentence = $startsOn !== null && $todayKey < $startsOn
                ? 'Not started · starts '.Carbon::parse($startsOn, 'UTC')->format('j M Y')
                : 'Not started · no time logged yet';
        } else {
            $status = $this->compareStatus($actual, $total, $toDate);
            $sentence = match ($status) {
                PlanTrackingStatus::OverBudget => 'Over budget: '.$this->hours($actual).' logged of '.$this->hours($total).' planned',
                PlanTrackingStatus::Behind => 'Behind: '.$this->hours($actual).' logged of '.$this->hours($toDate).' planned to date',
                PlanTrackingStatus::Ahead => 'Ahead: '.$this->hours($actual).' logged of '.$this->hours($toDate).' planned to date',
                default => 'On track: '.$this->hours($actual).' logged of '.$this->hours($toDate).' planned to date',
            };
        }
        if ($attentionCount > 0) {
            $sentence .= ' · '.$attentionCount.($attentionCount === 1 ? ' thing needs attention' : ' things need attention');
        }

        return [$status, $sentence];
    }

    /**
     * Rules 2 to 5 of §6, for an actual time above 0.
     */
    private function compareStatus(int $actual, int $total, int $toDate): PlanTrackingStatus
    {
        if ($actual > $total) {
            return PlanTrackingStatus::OverBudget;
        }
        if ($actual < self::BEHIND_RATIO * $toDate) {
            return PlanTrackingStatus::Behind;
        }
        if ($actual > self::AHEAD_RATIO * $toDate) {
            return PlanTrackingStatus::Ahead;
        }

        return PlanTrackingStatus::OnTrack;
    }

    /**
     * Rows per person (and per role line) of the compared plan, plus everyone who logged time without a line in it.
     * Status per row uses the rules of §6 with the person's own numbers; "unplanned" for time without a line.
     *
     * @param  list<PlanSourceLine>  $lines
     * @param  Collection<int, ProjectAllocation>  $liveAllocations
     * @param  array<string, array<string, int>>  $actuals
     * @param  array<string, Member>  $members
     * @param  array<string, int|null>  $billRates  Keyed by member ID
     * @return list<TrackingPerson>
     */
    private function people(array $lines, Collection $liveAllocations, array $actuals, array $members, string $currentWeek, bool $withCosts, array $billRates): array
    {
        $liveIds = [];
        $liveByMember = [];
        foreach ($liveAllocations as $allocation) {
            $liveIds[$allocation->getKey()] = true;
            if ($allocation->member_id !== null) {
                $liveByMember[$allocation->member_id] = $allocation->getKey();
            }
        }

        /** @var array<string, array{allocation_id: string|null, member_id: string|null, role_label: string|null, weeks: array<string, int>}> $rows */
        $rows = [];
        foreach ($lines as $index => $line) {
            $key = $line['member_id'] !== null ? 'member:'.$line['member_id'] : 'role:'.$index;
            if (! isset($rows[$key])) {
                $allocationId = $line['allocation_id'] !== null && isset($liveIds[$line['allocation_id']])
                    ? $line['allocation_id']
                    : ($line['member_id'] !== null ? ($liveByMember[$line['member_id']] ?? null) : null);
                $rows[$key] = [
                    'allocation_id' => $allocationId,
                    'member_id' => $line['member_id'],
                    'role_label' => $line['role_label'],
                    'weeks' => [],
                ];
            }
            foreach ($line['weeks'] as $weekKey => $seconds) {
                $rows[$key]['weeks'][$weekKey] = ($rows[$key]['weeks'][$weekKey] ?? 0) + $seconds;
            }
        }

        $people = [];
        foreach ($rows as $row) {
            $memberId = $row['member_id'];
            $plannedTotal = array_sum($row['weeks']);
            $plannedToDate = $this->sumToDate($row['weeks'], $currentWeek);
            $actualToDate = $memberId !== null ? $this->sumToDate($actuals[$memberId] ?? [], $currentWeek) : 0;
            $status = $actualToDate === 0
                ? PlanTrackingStatus::NotStarted
                : $this->compareStatus($actualToDate, $plannedTotal, $plannedToDate);
            $people[] = $this->personRow(
                $row['allocation_id'],
                $memberId,
                $memberId !== null ? ($members[$memberId] ?? null) : null,
                $row['role_label'],
                $plannedTotal,
                $plannedToDate,
                $actualToDate,
                $status->value,
                $withCosts,
                $memberId !== null ? ($billRates[$memberId] ?? null) : null,
            );
        }

        // People who logged time but have no line in the compared plan
        foreach ($actuals as $memberId => $weeks) {
            if (isset($rows['member:'.$memberId])) {
                continue;
            }
            $actualToDate = $this->sumToDate($weeks, $currentWeek);
            if ($actualToDate === 0) {
                continue;
            }
            $people[] = $this->personRow(
                $liveByMember[$memberId] ?? null,
                $memberId,
                $members[$memberId] ?? null,
                null,
                0,
                0,
                $actualToDate,
                'unplanned',
                $withCosts,
                $billRates[$memberId] ?? null,
            );
        }

        return $people;
    }

    /**
     * @return TrackingPerson
     */
    private function personRow(
        ?string $allocationId,
        ?string $memberId,
        ?Member $member,
        ?string $roleLabel,
        int $plannedTotal,
        int $plannedToDate,
        int $actualToDate,
        string $status,
        bool $withCosts,
        ?int $billRate,
    ): array {
        $money = null;
        if ($withCosts) {
            $costRate = $member?->cost_rate;
            $money = [
                'planned_billable' => $this->amount($plannedTotal, $billRate),
                'actual_billable' => $this->amount($actualToDate, $billRate),
                'planned_cost' => $this->amount($plannedTotal, $costRate),
                'actual_cost' => $this->amount($actualToDate, $costRate),
                // A8: planned money up to and including the current week, compared with the actual money
                'planned_billable_to_date' => $this->amount($plannedToDate, $billRate),
                'planned_cost_to_date' => $this->amount($plannedToDate, $costRate),
            ];
        }

        return [
            'allocation_id' => $allocationId,
            'member_id' => $memberId,
            'name' => $member?->user->name ?? $roleLabel ?? 'Former member',
            'role_label' => $roleLabel,
            'planned_total' => $plannedTotal,
            'planned_to_date' => $plannedToDate,
            'actual_to_date' => $actualToDate,
            'variance' => $actualToDate - $plannedToDate,
            'status' => $status,
            'money' => $money,
        ];
    }

    /**
     * Money of the whole plan, the sum of the per-person rows. Margin is billable minus cost of the actual time,
     * planned margin the same for the planned total.
     *
     * @param  list<TrackingPerson>  $people
     * @return TrackingMoney
     */
    private function money(array $people): array
    {
        $plannedBillable = 0;
        $actualBillable = 0;
        $plannedCost = 0;
        $actualCost = 0;
        $plannedBillableToDate = 0;
        $plannedCostToDate = 0;
        foreach ($people as $person) {
            if ($person['money'] === null) {
                continue;
            }
            $plannedBillableToDate += $person['money']['planned_billable_to_date'];
            $plannedCostToDate += $person['money']['planned_cost_to_date'];
            $plannedBillable += $person['money']['planned_billable'];
            $actualBillable += $person['money']['actual_billable'];
            $plannedCost += $person['money']['planned_cost'];
            $actualCost += $person['money']['actual_cost'];
        }

        return [
            'planned_billable' => $plannedBillable,
            'actual_billable' => $actualBillable,
            'planned_cost' => $plannedCost,
            'actual_cost' => $actualCost,
            'margin' => $actualBillable - $actualCost,
            'planned_margin' => $plannedBillable - $plannedCost,
            'planned_billable_to_date' => $plannedBillableToDate,
            'planned_cost_to_date' => $plannedCostToDate,
        ];
    }

    /**
     * Cents for the seconds at a rate in cents per hour, rounded like PlanLineResource.
     */
    private function amount(int $seconds, ?int $ratePerHour): int
    {
        return $ratePerHour === null ? 0 : (int) round($seconds * $ratePerHour / 3600);
    }

    /**
     * The "Needs attention" list of §6, worked out from the live plan. Sorted by type (in the order of §6),
     * then by the order of the lines.
     *
     * @param  Collection<int, ProjectAllocation>  $liveAllocations
     * @param  array<string, array<string, int>>  $actuals
     * @param  array<string, Member>  $members
     * @return list<TrackingAttentionItem>
     */
    private function attention(Project $project, Collection $liveAllocations, array $actuals, array $members, string $currentWeek, string $todayKey): array
    {
        $endsOn = $project->ends_on?->format(WeekService::DATE_FORMAT);

        /** @var array<string, array<string, int>> $lineWeeks Planned seconds per live line, keyed by allocation ID then week */
        $lineWeeks = [];
        foreach ($this->linesFromLive($liveAllocations) as $line) {
            if ($line['allocation_id'] !== null) {
                $lineWeeks[$line['allocation_id']] = $line['weeks'];
            }
        }

        // Capacity and firm load of the planned people from the current week on (a fixed number of queries)
        $horizon = $this->fixHorizon($lineWeeks, $currentWeek, $endsOn);
        $plannedMembers = [];
        foreach ($liveAllocations as $allocation) {
            if ($allocation->member === null) {
                continue;
            }
            $last = array_key_last($lineWeeks[$allocation->getKey()] ?? []);
            if ($last !== null && $last >= $currentWeek) {
                $plannedMembers[$allocation->member->getKey()] = $allocation->member;
            }
        }
        $capacities = [];
        $loads = [];
        if (count($plannedMembers) > 0) {
            $capacities = $this->capacityService->capacitiesFor($plannedMembers, $horizon);
            $loads = $this->loadService->loadFor($plannedMembers, $horizon);
        }

        $items = [
            PlanAttentionType::OverCapacity->value => [],
            PlanAttentionType::UnplannedTime->value => [],
            PlanAttentionType::UnderBurn->value => [],
            PlanAttentionType::PastEnd->value => [],
            PlanAttentionType::UnassignedRole->value => [],
            PlanAttentionType::LeaveConflict->value => [],
        ];

        $plannedMemberIds = [];
        foreach ($liveAllocations as $allocation) {
            $weeks = $lineWeeks[$allocation->getKey()] ?? [];
            $member = $allocation->member;
            if ($member !== null) {
                $plannedMemberIds[$member->getKey()] = true;
                $countsAsTentative = $allocation->is_tentative || $project->plan_status === PlanStatus::Estimate;
                $memberCapacities = $capacities[$member->getKey()] ?? [];
                $memberLoads = $loads[$member->getKey()] ?? [];
                $capacitySeconds = [];
                $firmSeconds = [];
                foreach ($horizon as $weekKey) {
                    $capacitySeconds[$weekKey] = isset($memberCapacities[$weekKey]) ? $memberCapacities[$weekKey]->seconds : 0;
                    $firmSeconds[$weekKey] = isset($memberLoads[$weekKey]) ? $memberLoads[$weekKey]->firmSeconds : 0;
                }
                if (! $countsAsTentative) {
                    $item = $this->overCapacityItem($allocation, $member, $weeks, $capacitySeconds, $firmSeconds, $currentWeek, $endsOn, $horizon);
                    if ($item !== null) {
                        $items[PlanAttentionType::OverCapacity->value][] = $item;
                    }
                }
                $item = $this->underBurnItem($allocation, $member, $weeks, $actuals[$member->getKey()] ?? [], $currentWeek);
                if ($item !== null) {
                    $items[PlanAttentionType::UnderBurn->value][] = $item;
                }
                $item = $this->leaveConflictItem($allocation, $member, $weeks, $capacitySeconds, $currentWeek, $horizon);
                if ($item !== null) {
                    $items[PlanAttentionType::LeaveConflict->value][] = $item;
                }
            } else {
                $item = $this->unassignedRoleItem($allocation, $weeks, $currentWeek, $todayKey);
                if ($item !== null) {
                    $items[PlanAttentionType::UnassignedRole->value][] = $item;
                }
            }
            if ($endsOn !== null) {
                $item = $this->pastEndItem($project, $allocation, $weeks, $endsOn);
                if ($item !== null) {
                    $items[PlanAttentionType::PastEnd->value][] = $item;
                }
            }
        }

        foreach ($actuals as $memberId => $weeks) {
            if (isset($plannedMemberIds[$memberId]) || array_sum($weeks) === 0) {
                continue;
            }
            $items[PlanAttentionType::UnplannedTime->value][] = $this->unplannedTimeItem($memberId, $members[$memberId] ?? null, $weeks);
        }

        $list = [];
        foreach ($items as $typeItems) {
            foreach ($typeItems as $item) {
                $list[] = $item;
            }
        }

        return $list;
    }

    /**
     * Weeks in which fixes look for room: from the current week to some weeks after the end of the live plan
     * (or of the project window), at most FIX_HORIZON_MAX_WEEKS weeks.
     *
     * @param  array<string, array<string, int>>  $lineWeeks
     * @return non-empty-list<string>
     */
    private function fixHorizon(array $lineWeeks, string $currentWeek, ?string $endsOn): array
    {
        $last = $currentWeek;
        foreach ($lineWeeks as $weeks) {
            $lastWeek = array_key_last($weeks);
            if ($lastWeek !== null && $lastWeek > $last) {
                $last = $lastWeek;
            }
        }
        if ($endsOn !== null && $endsOn > $last) {
            $last = $endsOn;
        }
        $from = Carbon::parse($currentWeek, 'UTC');
        $to = $this->weekService->mondayOf(Carbon::parse($last, 'UTC'))->addWeeks(self::FIX_HORIZON_EXTRA_WEEKS);
        $max = $from->copy()->addWeeks(self::FIX_HORIZON_MAX_WEEKS - 1);
        if ($to->gt($max)) {
            $to = $max;
        }
        $weekKeys = $this->weekService->weekKeysBetween($from, $to);

        return count($weekKeys) > 0 ? $weekKeys : [$currentWeek];
    }

    /**
     * over_capacity: from the current week on, the firm load of the member is over their capacity in a week where
     * this line has hours (the red cell rule of the Plan grid). Weeks without any capacity are leave conflicts instead.
     * Fix: move the excess (at most the hours of this line) to the next week with enough spare capacity, within the
     * project window; if no week has room, "Find someone".
     *
     * @param  array<string, int>  $weeks  Planned seconds of the line
     * @param  array<string, int>  $capacity  Capacity per horizon week
     * @param  array<string, int>  $firm  Firm load per horizon week
     * @param  list<string>  $horizon
     * @return TrackingAttentionItem|null
     */
    private function overCapacityItem(ProjectAllocation $allocation, Member $member, array $weeks, array $capacity, array $firm, string $currentWeek, ?string $endsOn, array $horizon): ?array
    {
        $excessByWeek = [];
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey < $currentWeek || $seconds <= 0 || ! isset($capacity[$weekKey])) {
                continue;
            }
            if ($capacity[$weekKey] === 0 || $firm[$weekKey] <= $capacity[$weekKey]) {
                continue;
            }
            $excessByWeek[$weekKey] = min($firm[$weekKey] - $capacity[$weekKey], $seconds);
        }
        if (count($excessByWeek) === 0) {
            return null;
        }

        $spare = [];
        foreach ($horizon as $weekKey) {
            $spare[$weekKey] = $capacity[$weekKey] - $firm[$weekKey];
        }
        $newWeeks = $weeks;
        $changed = [];
        foreach ($excessByWeek as $weekKey => $excess) {
            foreach ($horizon as $target) {
                if ($target <= $weekKey || ($endsOn !== null && $target > $endsOn)) {
                    continue;
                }
                if ($capacity[$target] === 0 || $spare[$target] < $excess) {
                    continue;
                }
                $spare[$target] -= $excess;
                $newWeeks[$weekKey] = ($newWeeks[$weekKey] ?? 0) - $excess;
                $newWeeks[$target] = ($newWeeks[$target] ?? 0) + $excess;
                $changed[$weekKey] = true;
                $changed[$target] = true;

                break;
            }
        }

        $overWeeks = array_keys($excessByWeek);
        $totalExcess = array_sum($excessByWeek);
        if (count($changed) > 0) {
            $fix = ['action' => 'upsert_cells', 'params' => ['cells' => $this->cells($allocation, $newWeeks, $changed)]];
        } else {
            $fix = ['action' => 'find_someone', 'params' => [
                'role_label' => $member->job_title ?? $allocation->role_label,
                'from' => $overWeeks[0],
                'to' => $this->sundayOf($overWeeks[count($overWeeks) - 1]),
            ]];
        }

        return $this->item(
            PlanAttentionType::OverCapacity,
            $allocation,
            $member,
            $overWeeks,
            'Over capacity in '.$this->weeksText(count($overWeeks)).' by '.$this->hours($totalExcess),
            $fix,
        );
    }

    /**
     * under_burn: the actual time of the member is under 50% of the line's plan in 2 or more finished weeks in a row
     * (consecutive weeks before the current week, each with planned time). Fix: open the row menu.
     *
     * @param  array<string, int>  $weeks  Planned seconds of the line
     * @param  array<string, int>  $actual  Actual seconds of the member
     * @return TrackingAttentionItem|null
     */
    private function underBurnItem(ProjectAllocation $allocation, Member $member, array $weeks, array $actual, string $currentWeek): ?array
    {
        $flagged = [];
        $run = [];
        $previous = null;
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey >= $currentWeek) {
                break;
            }
            $isUnder = $seconds > 0 && ($actual[$weekKey] ?? 0) < self::UNDER_BURN_RATIO * $seconds;
            $isNext = $previous !== null && Carbon::parse($previous, 'UTC')->addWeek()->format(WeekService::DATE_FORMAT) === $weekKey;
            if (! $isUnder || ! $isNext) {
                if (count($run) >= self::UNDER_BURN_MIN_WEEKS) {
                    array_push($flagged, ...$run);
                }
                $run = [];
            }
            if ($isUnder) {
                $run[] = $weekKey;
            }
            $previous = $weekKey;
        }
        if (count($run) >= self::UNDER_BURN_MIN_WEEKS) {
            array_push($flagged, ...$run);
        }
        if (count($flagged) === 0) {
            return null;
        }

        return $this->item(
            PlanAttentionType::UnderBurn,
            $allocation,
            $member,
            $flagged,
            'Logged under half of the plan in '.$this->weeksText(count($flagged)),
            ['action' => 'open_row_menu', 'params' => ['allocation_id' => $allocation->getKey()]],
        );
    }

    /**
     * leave_conflict: from the current week on, the line has hours in a week where the member has no capacity
     * (leave, holidays, outside the availability window). Fix: move those hours to the next week with capacity;
     * if there is none, open the row menu.
     *
     * @param  array<string, int>  $weeks  Planned seconds of the line
     * @param  array<string, int>  $capacity  Capacity per horizon week
     * @param  list<string>  $horizon
     * @return TrackingAttentionItem|null
     */
    private function leaveConflictItem(ProjectAllocation $allocation, Member $member, array $weeks, array $capacity, string $currentWeek, array $horizon): ?array
    {
        $conflicts = [];
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey >= $currentWeek && $seconds > 0 && isset($capacity[$weekKey]) && $capacity[$weekKey] === 0) {
                $conflicts[$weekKey] = $seconds;
            }
        }
        if (count($conflicts) === 0) {
            return null;
        }

        $newWeeks = $weeks;
        $changed = [];
        foreach ($conflicts as $weekKey => $seconds) {
            foreach ($horizon as $target) {
                if ($target <= $weekKey || $capacity[$target] === 0) {
                    continue;
                }
                $newWeeks[$weekKey] = 0;
                $newWeeks[$target] = ($newWeeks[$target] ?? 0) + $seconds;
                $changed[$weekKey] = true;
                $changed[$target] = true;

                break;
            }
        }

        $fix = count($changed) > 0
            ? ['action' => 'upsert_cells', 'params' => ['cells' => $this->cells($allocation, $newWeeks, $changed)]]
            : ['action' => 'open_row_menu', 'params' => ['allocation_id' => $allocation->getKey()]];

        return $this->item(
            PlanAttentionType::LeaveConflict,
            $allocation,
            $member,
            array_keys($conflicts),
            $this->hours(array_sum($conflicts)).' planned in '.$this->weeksText(count($conflicts)).' without capacity',
            $fix,
        );
    }

    /**
     * past_end: the line has hours in weeks that start after the last day of the project.
     * Fix: stretch the line to the project end (from its first week, or from the project start if the whole
     * line is after the end).
     *
     * @param  array<string, int>  $weeks  Planned seconds of the line
     * @return TrackingAttentionItem|null
     */
    private function pastEndItem(Project $project, ProjectAllocation $allocation, array $weeks, string $endsOn): ?array
    {
        $after = [];
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey > $endsOn && $seconds > 0) {
                $after[$weekKey] = $seconds;
            }
        }
        if (count($after) === 0) {
            return null;
        }

        $params = ['ends_on' => $endsOn];
        $firstWeek = array_key_first($weeks);
        if ($firstWeek !== null && $firstWeek > $endsOn) {
            $startsOn = $project->starts_on?->format(WeekService::DATE_FORMAT);
            $params['starts_on'] = $startsOn !== null && $startsOn <= $endsOn
                ? $startsOn
                : $this->weekService->weekKey(Carbon::parse($endsOn, 'UTC'));
        }

        return $this->item(
            PlanAttentionType::PastEnd,
            $allocation,
            $allocation->member,
            array_keys($after),
            $this->hours(array_sum($after)).' planned after the project ends ('.Carbon::parse($endsOn, 'UTC')->format('j M Y').')',
            ['action' => 'stretch', 'params' => $params],
        );
    }

    /**
     * unassigned_role: a role line has hours in a week from the current week until 14 days from today.
     * Fix: "Find someone" with the role, from the first of those weeks to the end of the line.
     *
     * @param  array<string, int>  $weeks  Planned seconds of the line
     * @return TrackingAttentionItem|null
     */
    private function unassignedRoleItem(ProjectAllocation $allocation, array $weeks, string $currentWeek, string $todayKey): ?array
    {
        $until = Carbon::parse($todayKey, 'UTC')->addDays(self::UNASSIGNED_ROLE_DAYS)->format(WeekService::DATE_FORMAT);
        $soon = [];
        foreach ($weeks as $weekKey => $seconds) {
            if ($weekKey >= $currentWeek && $weekKey <= $until && $seconds > 0) {
                $soon[$weekKey] = $seconds;
            }
        }
        if (count($soon) === 0) {
            return null;
        }
        $soonWeeks = array_keys($soon);
        $lastWeek = (string) array_key_last($weeks);

        return $this->item(
            PlanAttentionType::UnassignedRole,
            $allocation,
            null,
            $soonWeeks,
            ($allocation->role_label ?? 'Role').' has '.$this->hours(array_sum($soon)).' in the next 2 weeks and nobody assigned',
            ['action' => 'find_someone', 'params' => [
                'role_label' => $allocation->role_label,
                'from' => $soonWeeks[0],
                'to' => $this->sundayOf($lastWeek),
            ]],
        );
    }

    /**
     * unplanned_time: the member logged time on the project but has no line.
     * Fix: add a line with the actual time so far, spread over the weeks in which the time was logged.
     *
     * @param  array<string, int>  $actual  Actual seconds of the member per week
     * @return TrackingAttentionItem
     */
    private function unplannedTimeItem(string $memberId, ?Member $member, array $actual): array
    {
        $weeks = [];
        foreach ($actual as $weekKey => $seconds) {
            if ($seconds > 0) {
                $weeks[] = $weekKey;
            }
        }
        sort($weeks);
        $total = array_sum($actual);

        return [
            'type' => PlanAttentionType::UnplannedTime->value,
            'allocation_id' => null,
            'member_id' => $memberId,
            'member_name' => $member?->user->name,
            'role_label' => null,
            'weeks' => $weeks,
            'detail' => $this->hours($total).' logged without a plan line',
            'fix' => ['action' => 'create_allocation', 'params' => [
                'member_id' => $memberId,
                'total_seconds' => $total,
                'starts_on' => $weeks[0] ?? null,
                'ends_on' => count($weeks) > 0 ? $this->sundayOf($weeks[count($weeks) - 1]) : null,
            ]],
        ];
    }

    /**
     * @param  list<string>  $weeks
     * @param  array{action: string, params: array<string, mixed>}  $fix
     * @return TrackingAttentionItem
     */
    private function item(PlanAttentionType $type, ProjectAllocation $allocation, ?Member $member, array $weeks, string $detail, array $fix): array
    {
        return [
            'type' => $type->value,
            'allocation_id' => $allocation->getKey(),
            'member_id' => $member?->getKey(),
            'member_name' => $member?->user->name,
            'role_label' => $allocation->role_label,
            'weeks' => $weeks,
            'detail' => $detail,
            'fix' => $fix,
        ];
    }

    /**
     * Cells for "upsert_cells" with the new absolute seconds of the changed weeks (0 removes a cell).
     *
     * @param  array<string, int>  $newWeeks
     * @param  array<string, true>  $changed
     * @return list<array{allocation_id: string, week_start: string, seconds: int}>
     */
    private function cells(ProjectAllocation $allocation, array $newWeeks, array $changed): array
    {
        $weekKeys = array_keys($changed);
        sort($weekKeys);
        $cells = [];
        foreach ($weekKeys as $weekKey) {
            $cells[] = [
                'allocation_id' => $allocation->getKey(),
                'week_start' => $weekKey,
                'seconds' => max(0, $newWeeks[$weekKey] ?? 0),
            ];
        }

        return $cells;
    }

    private function sundayOf(string $weekKey): string
    {
        return Carbon::parse($weekKey, 'UTC')->addDays(6)->format(WeekService::DATE_FORMAT);
    }

    private function weeksText(int $count): string
    {
        return $count === 1 ? '1 week' : $count.' weeks';
    }

    /**
     * Hours for the sentences, with at most one decimal ("12h", "7.5h").
     */
    private function hours(int $seconds): string
    {
        $hours = round($seconds / 3600, 1);

        return (floor($hours) === $hours ? number_format($hours, 0, '.', '') : number_format($hours, 1, '.', '')).'h';
    }
}
