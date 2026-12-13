<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\PlanTrackingCompare;
use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Service\Dto\Resourcing\PlanVsActualFiltersDto;
use App\Service\Dto\Resourcing\PlanVsActualReportDto;
use App\Service\TimezoneService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A8: plan vs actual over many projects, rolled up by client.
 *
 * - Planned time comes from the approved plan: the latest saved version by default (the baseline or the latest change
 *   after approval), or the baseline, or the live plan. A project without the requested version uses its live plan;
 *   plan_source says which one was used.
 * - Actual time is all time on the project (no breaks, a running entry until now), grouped by ISO week in the timezone
 *   of the member's user, like the project Tracking tab.
 * - The window is whole weeks: from the week of "from" (or the first planned or tracked week) up to and including the
 *   week of "to" (today by default). The current week counts in full, like the Tracking tab's "to date".
 * - Money (with resourcing:view-costs) is time × rate: the billable rate of the member on the project (project member,
 *   project, member, organization; none if the project is not billable) and the member's cost rate. Role lines without a
 *   person use the project rate (or the organization rate) and have no cost.
 * - A project, client or total is flagged when its actual time is outside ±threshold % of its planned time
 *   (organizations.plan_variance_threshold), or when time was tracked without a plan.
 *
 * The number of queries does not depend on the number of projects, people or weeks.
 *
 * @phpstan-type Money array{
 *     planned_billable: int,
 *     actual_billable: int,
 *     variance_billable: int,
 *     planned_cost: int,
 *     actual_cost: int,
 *     variance_cost: int,
 *     planned_margin: int,
 *     actual_margin: int,
 * }
 * @phpstan-type Figures array{
 *     planned_total_seconds: int,
 *     planned_seconds: int,
 *     actual_seconds: int,
 *     variance_seconds: int,
 *     variance_percent: float|null,
 *     status: string,
 *     flagged: bool,
 *     money: Money|null,
 * }
 * @phpstan-type ProjectRow array{
 *     project_id: string,
 *     name: string,
 *     color: string,
 *     client_id: string|null,
 *     client_name: string|null,
 *     is_archived: bool,
 *     is_billable: bool,
 *     plan_status: string,
 *     plan_source: string,
 *     version_number: int|null,
 *     starts_on: string|null,
 *     ends_on: string|null,
 *     figures: Figures,
 * }
 * @phpstan-type ClientRow array{
 *     client_id: string|null,
 *     client_name: string|null,
 *     project_count: int,
 *     flagged_project_count: int,
 *     figures: Figures,
 * }
 * @phpstan-type Line array{member_id: string|null, weeks: array<string, int>}
 */
class PlanVsActualService
{
    public const string SOURCE_VERSION = 'version';

    public const string SOURCE_BASELINE = 'baseline';

    public const string SOURCE_LIVE = 'live';

    public function __construct(
        private readonly WeekService $weekService,
        private readonly PlanTrackingService $trackingService,
        private readonly TimezoneService $timezoneService,
    ) {}

    /**
     * @param  CarbonInterface  $today  The current day, in the timezone of the viewer
     * @param  bool  $withCosts  Whether money is worked out (resourcing:view-costs)
     */
    public function report(
        Organization $organization,
        PlanVsActualFiltersDto $filters,
        CarbonInterface $today,
        bool $withCosts,
    ): PlanVsActualReportDto {
        $todayKey = Carbon::instance($today)->format(WeekService::DATE_FORMAT);
        $currentWeek = $this->weekService->weekKey(Carbon::parse($todayKey, 'UTC'));
        $toWeek = $this->weekService->weekKey(Carbon::parse($filters->to ?? $todayKey, 'UTC'));
        $fromWeek = $filters->from !== null ? $this->weekService->weekKey(Carbon::parse($filters->from, 'UTC')) : null;
        $threshold = $organization->plan_variance_threshold;

        $projects = $this->projects($organization, $filters);
        $projectIds = array_values($projects->map(fn (Project $project): string => $project->id)->all());

        $lines = [];
        $sources = [];
        if (count($projectIds) > 0) {
            [$lines, $sources] = $this->planLines($projectIds, $filters->compare);
        }

        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user')
            ->get()
            ->keyBy('id');
        $actuals = count($projectIds) > 0 ? $this->actualSeconds($projectIds, $members, $fromWeek, $toWeek) : [];
        $projectMemberRates = $withCosts && count($projectIds) > 0 ? $this->projectMemberRates($projectIds) : [];

        $rows = [];
        foreach ($projects as $project) {
            $projectId = $project->getKey();
            $source = $sources[$projectId] ?? ['source' => self::SOURCE_LIVE, 'number' => null];
            $figures = $this->projectFigures(
                $organization,
                $project,
                $lines[$projectId] ?? [],
                $actuals[$projectId] ?? [],
                $members,
                $projectMemberRates[$projectId] ?? [],
                $fromWeek,
                $toWeek,
                $threshold,
                $withCosts,
            );
            $rows[] = [
                'project_id' => $projectId,
                'name' => $project->name,
                'color' => $project->color,
                'client_id' => $project->client_id,
                'client_name' => $project->client?->name,
                'is_archived' => $project->is_archived,
                'is_billable' => $project->is_billable,
                'plan_status' => $project->plan_status->value,
                'plan_source' => $source['source'],
                'version_number' => $source['number'],
                'starts_on' => $project->starts_on?->format(WeekService::DATE_FORMAT),
                'ends_on' => $project->ends_on?->format(WeekService::DATE_FORMAT),
                'figures' => $figures,
            ];
        }

        usort($rows, function (array $a, array $b): int {
            $byClient = $this->compareNullableNames($a['client_name'], $b['client_name']);
            if ($byClient !== 0) {
                return $byClient;
            }
            $byName = strcasecmp($a['name'], $b['name']);

            return $byName !== 0 ? $byName : strcmp($a['project_id'], $b['project_id']);
        });

        return new PlanVsActualReportDto(
            from: $fromWeek,
            to: $toWeek,
            currentWeek: $currentWeek,
            threshold: $threshold,
            compare: $filters->compare,
            projects: $rows,
            clients: $this->clientRows($rows, $threshold, $withCosts),
            totals: $this->sumFigures(array_map(fn (array $row): array => $row['figures'], $rows), $threshold, $withCosts),
        );
    }

    /**
     * Projects of the report with their client. Without include_without_plan, only projects that have a plan line or a
     * saved plan version.
     *
     * @return Collection<int, Project>
     */
    private function projects(Organization $organization, PlanVsActualFiltersDto $filters): Collection
    {
        $query = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('client');
        if (! $filters->includeArchived) {
            $query->whereNull('archived_at');
        }
        if ($filters->clientIds !== null) {
            $query->whereIn('client_id', $filters->clientIds);
        }
        if ($filters->projectIds !== null) {
            $query->whereIn('id', $filters->projectIds);
        }
        if (! $filters->includeWithoutPlan) {
            $query->where(function (Builder $builder): void {
                $builder->whereExists(function (QueryBuilder $subQuery): void {
                    $subQuery->selectRaw('1')
                        ->from('project_allocations')
                        ->whereColumn('project_allocations.project_id', 'projects.id');
                })->orWhereExists(function (QueryBuilder $subQuery): void {
                    $subQuery->selectRaw('1')
                        ->from('plan_versions')
                        ->whereColumn('plan_versions.project_id', 'projects.id');
                });
            });
        }

        return $query->get();
    }

    /**
     * Plan lines per project from the compared plan: the requested version, the live plan as fallback.
     * Two queries: the versions and the live lines.
     *
     * @param  non-empty-list<string>  $projectIds
     * @return array{0: array<string, list<Line>>, 1: array<string, array{source: string, number: int|null}>}
     */
    private function planLines(array $projectIds, PlanTrackingCompare $compare): array
    {
        $lines = [];
        $sources = [];

        if ($compare !== PlanTrackingCompare::Live) {
            $versionQuery = PlanVersion::query()->whereIn('project_id', $projectIds);
            if ($compare === PlanTrackingCompare::Baseline) {
                $versionQuery->where('number', '=', 0);
            } else {
                $versionQuery->whereRaw('number = (select max(latest.number) from plan_versions as latest where latest.project_id = plan_versions.project_id)');
            }
            foreach ($versionQuery->get() as $version) {
                $projectLines = [];
                foreach ($this->trackingService->linesFromSnapshot($version) as $line) {
                    $projectLines[] = ['member_id' => $line['member_id'], 'weeks' => $line['weeks']];
                }
                $lines[$version->project_id] = $projectLines;
                $sources[$version->project_id] = [
                    'source' => $version->number === 0 ? self::SOURCE_BASELINE : self::SOURCE_VERSION,
                    'number' => $version->number,
                ];
            }
        }

        $liveProjectIds = array_values(array_filter($projectIds, fn (string $id): bool => ! isset($sources[$id])));
        if (count($liveProjectIds) > 0) {
            $rows = DB::table('allocation_weeks')
                ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
                ->whereIn('project_allocations.project_id', $liveProjectIds)
                ->where('allocation_weeks.seconds', '>', 0)
                ->select([
                    'project_allocations.project_id',
                    'project_allocations.id as allocation_id',
                    'project_allocations.member_id',
                    'allocation_weeks.week_start',
                    'allocation_weeks.seconds',
                ])
                ->get();
            /** @var array<string, array<string, Line>> $byAllocation */
            $byAllocation = [];
            foreach ($rows as $row) {
                /** @var object{project_id: string, allocation_id: string, member_id: string|null, week_start: string, seconds: int|string} $row */
                if (! isset($byAllocation[$row->project_id][$row->allocation_id])) {
                    $byAllocation[$row->project_id][$row->allocation_id] = ['member_id' => $row->member_id, 'weeks' => []];
                }
                $weekKey = $this->weekService->weekKey(Carbon::parse(substr((string) $row->week_start, 0, 10), 'UTC'));
                $byAllocation[$row->project_id][$row->allocation_id]['weeks'][$weekKey]
                    = ($byAllocation[$row->project_id][$row->allocation_id]['weeks'][$weekKey] ?? 0) + (int) $row->seconds;
            }
            foreach ($liveProjectIds as $projectId) {
                $lines[$projectId] = array_values($byAllocation[$projectId] ?? []);
                $sources[$projectId] = ['source' => self::SOURCE_LIVE, 'number' => null];
            }
        }

        return [$lines, $sources];
    }

    /**
     * Tracked seconds per project per member in the window, in one query. Weeks are ISO weeks in the timezone of the
     * member's user. Break entries do not count, a running time entry counts until now.
     *
     * @param  non-empty-list<string>  $projectIds
     * @param  \Illuminate\Support\Collection<string, Member>  $members  With user loaded
     * @return array<string, array<string, int>> Keyed by project ID, then by member ID
     */
    private function actualSeconds(array $projectIds, \Illuminate\Support\Collection $members, ?string $fromWeek, string $toWeek): array
    {
        if ($members->isEmpty()) {
            return [];
        }
        $values = [];
        $bindings = [];
        foreach ($members as $member) {
            $timezone = $this->timezoneService->getTimezoneFromUser($member->user);
            $name = $timezone->getName();
            // Offset timezones like "+01:00" are applied as a shift (see LoadService)
            $isOffset = preg_match('/^[+\-]\d/', $name) === 1;
            $values[] = '(CAST(? AS uuid), CAST(? AS text), CAST(? AS integer))';
            $bindings[] = $member->getKey();
            $bindings[] = $isOffset ? 'UTC' : $name;
            $bindings[] = $isOffset ? $this->timezoneService->getShiftFromUtc($timezone) : 0;
        }
        $projectPlaceholders = implode(', ', array_fill(0, count($projectIds), 'CAST(? AS uuid)'));

        // Every timezone is within one day of UTC, so this range contains every local week of the window
        $rangeEnd = Carbon::parse($toWeek, 'UTC')->addWeek()->addDay();
        $rangeStart = $fromWeek !== null ? Carbon::parse($fromWeek, 'UTC')->subDay() : null;

        $inner = 'select time_entries.project_id as project_id, time_entries.member_id as member_id,'.
            ' to_char(date_trunc(\'week\', (time_entries.start AT TIME ZONE \'UTC\' AT TIME ZONE member_timezones.timezone) + make_interval(secs => member_timezones.shift)), \'YYYY-MM-DD\') as week_key,'.
            ' extract(epoch from (coalesce(time_entries."end", CAST(? AS timestamp)) - time_entries.start)) as seconds'.
            ' from time_entries'.
            ' join (values '.implode(', ', $values).') as member_timezones(member_id, timezone, shift) on member_timezones.member_id = time_entries.member_id'.
            ' where time_entries.project_id in ('.$projectPlaceholders.')'.
            ' and time_entries.type <> ?'.
            ' and time_entries.start < CAST(? AS timestamp)';
        $allBindings = [
            Carbon::now('UTC')->toDateTimeString(),
            ...$bindings,
            ...$projectIds,
            TimeEntryType::Break->value,
            $rangeEnd->toDateTimeString(),
        ];
        if ($rangeStart !== null) {
            $inner .= ' and time_entries.start >= CAST(? AS timestamp)';
            $allBindings[] = $rangeStart->toDateTimeString();
        }

        $sql = 'select tracked.project_id, tracked.member_id, round(sum(tracked.seconds)) as seconds'.
            ' from ('.$inner.') as tracked'.
            ' where tracked.week_key <= ?';
        $allBindings[] = $toWeek;
        if ($fromWeek !== null) {
            $sql .= ' and tracked.week_key >= ?';
            $allBindings[] = $fromWeek;
        }
        $sql .= ' group by tracked.project_id, tracked.member_id';

        $result = [];
        foreach (DB::select($sql, $allBindings) as $row) {
            /** @var object{project_id: string, member_id: string, seconds: int|string|float|null} $row */
            $result[$row->project_id][$row->member_id] = (int) $row->seconds;
        }

        return $result;
    }

    /**
     * Billable rates of the project members, in one query.
     *
     * @param  non-empty-list<string>  $projectIds
     * @return array<string, array<string, int|null>> Keyed by project ID, then by member ID
     */
    private function projectMemberRates(array $projectIds): array
    {
        $rates = [];
        $rows = ProjectMember::query()
            ->whereIn('project_id', $projectIds)
            ->get(['project_id', 'member_id', 'billable_rate']);
        foreach ($rows as $row) {
            $rates[$row->project_id][$row->member_id] = $row->billable_rate;
        }

        return $rates;
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, int>  $actual  Seconds keyed by member ID
     * @param  \Illuminate\Support\Collection<string, Member>  $members
     * @param  array<string, int|null>  $projectMemberRates
     * @return Figures
     */
    private function projectFigures(
        Organization $organization,
        Project $project,
        array $lines,
        array $actual,
        \Illuminate\Support\Collection $members,
        array $projectMemberRates,
        ?string $fromWeek,
        string $toWeek,
        int $threshold,
        bool $withCosts,
    ): array {
        $plannedTotal = 0;
        $planned = 0;
        $plannedBillable = 0;
        $plannedCost = 0;
        foreach ($lines as $line) {
            $member = $line['member_id'] !== null ? $members->get($line['member_id']) : null;
            $lineTotal = array_sum($line['weeks']);
            $lineInWindow = 0;
            foreach ($line['weeks'] as $weekKey => $seconds) {
                if ($weekKey <= $toWeek && ($fromWeek === null || $weekKey >= $fromWeek)) {
                    $lineInWindow += $seconds;
                }
            }
            $plannedTotal += $lineTotal;
            $planned += $lineInWindow;
            if ($withCosts) {
                $plannedBillable += $this->amount($lineInWindow, $this->billRate($organization, $project, $member, $line['member_id'], $projectMemberRates));
                $plannedCost += $this->amount($lineInWindow, $member?->cost_rate);
            }
        }

        $actualTotal = 0;
        $actualBillable = 0;
        $actualCost = 0;
        foreach ($actual as $memberId => $seconds) {
            $member = $members->get($memberId);
            $actualTotal += $seconds;
            if ($withCosts) {
                $actualBillable += $this->amount($seconds, $this->billRate($organization, $project, $member, $memberId, $projectMemberRates));
                $actualCost += $this->amount($seconds, $member?->cost_rate);
            }
        }

        return $this->figures(
            $plannedTotal,
            $planned,
            $actualTotal,
            $withCosts ? [$plannedBillable, $actualBillable, $plannedCost, $actualCost] : null,
            $threshold,
        );
    }

    /**
     * Billable rate with the precedence of time entries: project member, project, member, organization.
     * Null if the project is not billable. A role line (no member) uses the project or organization rate.
     *
     * @param  array<string, int|null>  $projectMemberRates
     */
    private function billRate(Organization $organization, Project $project, ?Member $member, ?string $memberId, array $projectMemberRates): ?int
    {
        if (! $project->is_billable) {
            return null;
        }

        return ($memberId !== null ? ($projectMemberRates[$memberId] ?? null) : null)
            ?? $project->billable_rate
            ?? $member->billable_rate
            ?? $organization->billable_rate;
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int}|null  $money  planned billable, actual billable, planned cost, actual cost
     * @return Figures
     */
    private function figures(int $plannedTotal, int $planned, int $actual, ?array $money, int $threshold): array
    {
        $status = PlanVariance::status($planned, $actual, $threshold);

        return [
            'planned_total_seconds' => $plannedTotal,
            'planned_seconds' => $planned,
            'actual_seconds' => $actual,
            'variance_seconds' => $actual - $planned,
            'variance_percent' => PlanVariance::percent($planned, $actual),
            'status' => $status,
            'flagged' => PlanVariance::isFlagged($status),
            'money' => $money === null ? null : [
                'planned_billable' => $money[0],
                'actual_billable' => $money[1],
                'variance_billable' => $money[1] - $money[0],
                'planned_cost' => $money[2],
                'actual_cost' => $money[3],
                'variance_cost' => $money[3] - $money[2],
                'planned_margin' => $money[0] - $money[2],
                'actual_margin' => $money[1] - $money[3],
            ],
        ];
    }

    /**
     * @param  list<Figures>  $list
     * @return Figures
     */
    private function sumFigures(array $list, int $threshold, bool $withCosts): array
    {
        $plannedTotal = 0;
        $planned = 0;
        $actual = 0;
        $money = [0, 0, 0, 0];
        foreach ($list as $figures) {
            $plannedTotal += $figures['planned_total_seconds'];
            $planned += $figures['planned_seconds'];
            $actual += $figures['actual_seconds'];
            if ($figures['money'] !== null) {
                $money[0] += $figures['money']['planned_billable'];
                $money[1] += $figures['money']['actual_billable'];
                $money[2] += $figures['money']['planned_cost'];
                $money[3] += $figures['money']['actual_cost'];
            }
        }

        return $this->figures($plannedTotal, $planned, $actual, $withCosts ? $money : null, $threshold);
    }

    /**
     * Projects rolled up by client (projects without a client together), sorted by client name, no client last.
     *
     * @param  list<ProjectRow>  $rows  Sorted by client name
     * @return list<ClientRow>
     */
    private function clientRows(array $rows, int $threshold, bool $withCosts): array
    {
        /** @var array<string, array{client_id: string|null, client_name: string|null, figures: list<Figures>, flagged: int}> $groups */
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['client_id'] ?? '';
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'client_id' => $row['client_id'],
                    'client_name' => $row['client_name'],
                    'figures' => [],
                    'flagged' => 0,
                ];
            }
            $groups[$key]['figures'][] = $row['figures'];
            if ($row['figures']['flagged']) {
                $groups[$key]['flagged']++;
            }
        }

        $clients = [];
        foreach ($groups as $group) {
            $clients[] = [
                'client_id' => $group['client_id'],
                'client_name' => $group['client_name'],
                'project_count' => count($group['figures']),
                'flagged_project_count' => $group['flagged'],
                'figures' => $this->sumFigures($group['figures'], $threshold, $withCosts),
            ];
        }

        return $clients;
    }

    private function compareNullableNames(?string $a, ?string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        if ($a === null) {
            return 1;
        }
        if ($b === null) {
            return -1;
        }

        return strcasecmp($a, $b);
    }

    /**
     * Cents for the seconds at a rate in cents per hour, rounded like the Tracking tab.
     */
    private function amount(int $seconds, ?int $ratePerHour): int
    {
        return $ratePerHour === null ? 0 : (int) round($seconds * $ratePerHour / 3600);
    }
}
