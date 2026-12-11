<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Project;
use App\Service\Dto\Resourcing\WeekLoadDto;
use App\Service\TimezoneService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Load of members per ISO week: planned time (firm and tentative) over all projects, and tracked time that is not
 * covered by a plan (D11). Tracked time is grouped by the ISO week in the timezone of the member's user.
 */
class LoadService
{
    public function __construct(
        private readonly TimezoneService $timezoneService,
    ) {}

    /**
     * Load of many members in many weeks with two queries, independent of the number of members and weeks.
     *
     * @param  iterable<Member>  $members
     * @param  list<string>  $weekKeys  Mondays of the weeks (Y-m-d)
     * @return array<string, array<string, WeekLoadDto>> Keyed by member ID, then by week key; every member and week is set
     */
    public function loadFor(iterable $members, array $weekKeys): array
    {
        $memberList = $this->memberCollection($members);
        if ($memberList->isEmpty() || count($weekKeys) === 0) {
            return [];
        }
        sort($weekKeys);
        $memberIds = array_values($memberList->map(fn (Member $member): string => $member->getKey())->all());

        $planned = $this->plannedSeconds($memberIds, $weekKeys[0], $weekKeys[count($weekKeys) - 1]);
        $unplanned = $this->trackedSeconds($memberList, $weekKeys, null);

        $result = [];
        foreach ($memberIds as $memberId) {
            foreach ($weekKeys as $weekKey) {
                $result[$memberId][$weekKey] = new WeekLoadDto(
                    $planned[$memberId][$weekKey]['firm'] ?? 0,
                    $planned[$memberId][$weekKey]['tentative'] ?? 0,
                    $unplanned[$memberId][$weekKey] ?? 0,
                );
            }
        }

        return $result;
    }

    /**
     * Tracked seconds of the members on the project per week, in one query (actual hours of plan lines, D5).
     *
     * @param  iterable<Member>  $members
     * @param  list<string>  $weekKeys  Mondays of the weeks (Y-m-d)
     * @return array<string, array<string, int>> Keyed by member ID, then by week key; weeks without tracked time are missing
     */
    public function actualSecondsOnProject(Project $project, iterable $members, array $weekKeys): array
    {
        $memberList = $this->memberCollection($members);
        if ($memberList->isEmpty() || count($weekKeys) === 0) {
            return [];
        }
        sort($weekKeys);

        return $this->trackedSeconds($memberList, $weekKeys, $project);
    }

    /**
     * Tracked seconds of the members per project per week over all projects, in one query (the "My plan" card).
     *
     * @param  iterable<Member>  $members
     * @param  list<string>  $weekKeys  Mondays of the weeks (Y-m-d)
     * @return array<string, array<string, array<string, int>>> Keyed by member ID, then by project ID (an empty string for
     *                                                          time without a project), then by week key; weeks without tracked time are missing
     */
    public function actualSecondsByProject(iterable $members, array $weekKeys): array
    {
        $memberList = $this->memberCollection($members);
        if ($memberList->isEmpty() || count($weekKeys) === 0) {
            return [];
        }
        sort($weekKeys);

        $result = [];
        foreach ($this->trackedRows($memberList, $weekKeys, null, true) as $row) {
            $result[$row['member_id']][$row['project_id'] ?? ''][$row['week_key']] = $row['seconds'];
        }

        return $result;
    }

    /**
     * @param  iterable<Member>  $members
     * @return Collection<int, Member>
     */
    private function memberCollection(iterable $members): Collection
    {
        $list = [];
        foreach ($members as $member) {
            $list[$member->getKey()] = $member;
        }
        $collection = new Collection(array_values($list));
        // The timezone of the user is needed for the week grouping of tracked time
        $collection->loadMissing('user');

        return $collection;
    }

    /**
     * @param  list<string>  $memberIds
     * @return array<string, array<string, array{firm: int, tentative: int}>>
     */
    private function plannedSeconds(array $memberIds, string $firstWeek, string $lastWeek): array
    {
        $rows = DB::table('allocation_weeks')
            ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
            ->join('projects', 'projects.id', '=', 'project_allocations.project_id')
            ->whereIn('project_allocations.member_id', $memberIds)
            ->where('allocation_weeks.week_start', '>=', $firstWeek)
            ->where('allocation_weeks.week_start', '<=', $lastWeek)
            ->groupBy('project_allocations.member_id', 'allocation_weeks.week_start')
            ->selectRaw(
                'project_allocations.member_id as member_id,'.
                ' to_char(allocation_weeks.week_start, \'YYYY-MM-DD\') as week_key,'.
                ' sum(case when project_allocations.is_tentative or projects.plan_status = ? then 0 else allocation_weeks.seconds end) as firm,'.
                ' sum(case when project_allocations.is_tentative or projects.plan_status = ? then allocation_weeks.seconds else 0 end) as tentative',
                [PlanStatus::Estimate->value, PlanStatus::Estimate->value]
            )
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, week_key: string, firm: int|string, tentative: int|string} $row */
            $result[$row->member_id][$row->week_key] = [
                'firm' => (int) $row->firm,
                'tentative' => (int) $row->tentative,
            ];
        }

        return $result;
    }

    /**
     * Tracked seconds per member per ISO week in the timezone of the member's user. Break entries do not count,
     * a running time entry counts until now. With a project, only time on that project counts; without one, only time
     * that is not covered by a plan line of the member (on a project without a line for the member, or without project).
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @param  non-empty-list<string>  $weekKeys  Sorted mondays of the weeks (Y-m-d)
     * @return array<string, array<string, int>>
     */
    private function trackedSeconds(Collection $members, array $weekKeys, ?Project $project): array
    {
        $result = [];
        foreach ($this->trackedRows($members, $weekKeys, $project, false) as $row) {
            $result[$row['member_id']][$row['week_key']] = $row['seconds'];
        }
        foreach ($result as &$weeks) {
            ksort($weeks);
        }
        unset($weeks);

        return $result;
    }

    /**
     * Tracked seconds per member (and per project with $byProject) per ISO week in the timezone of the member's user,
     * in one query. Break entries do not count, a running time entry counts until now. With a project, only time on that
     * project counts. Without a project: with $byProject all time counts, else only time that is not covered by a plan
     * line of the member (on a project without a line for the member, or without project).
     *
     * @param  Collection<int, Member>  $members  With user loaded
     * @param  non-empty-list<string>  $weekKeys  Sorted mondays of the weeks (Y-m-d)
     * @return list<array{member_id: string, project_id: string|null, week_key: string, seconds: int}> Only the asked weeks
     */
    private function trackedRows(Collection $members, array $weekKeys, ?Project $project, bool $byProject): array
    {
        $values = [];
        $bindings = [];
        foreach ($members as $member) {
            $timezone = $this->timezoneService->getTimezoneFromUser($member->user);
            $name = $timezone->getName();
            // Offset timezones like "+01:00" are applied as a shift, see TimezoneService::getLocalDateTimeSqlExpression
            $isOffset = preg_match('/^[+\-]\d/', $name) === 1;
            $values[] = '(CAST(? AS uuid), CAST(? AS text), CAST(? AS integer))';
            $bindings[] = $member->getKey();
            $bindings[] = $isOffset ? 'UTC' : $name;
            $bindings[] = $isOffset ? $this->timezoneService->getShiftFromUtc($timezone) : 0;
        }

        // Every timezone is within one day of UTC, so this range contains every local week that is asked for
        $rangeStart = Carbon::parse($weekKeys[0], 'UTC')->subDay();
        $rangeEnd = Carbon::parse($weekKeys[count($weekKeys) - 1], 'UTC')->addWeek()->addDay();

        $sql = 'select time_entries.member_id as member_id,'.
            ($byProject ? ' time_entries.project_id as project_id,' : ' null as project_id,').
            ' to_char(date_trunc(\'week\', (time_entries.start AT TIME ZONE \'UTC\' AT TIME ZONE member_timezones.timezone) + make_interval(secs => member_timezones.shift)), \'YYYY-MM-DD\') as week_key,'.
            ' round(sum(extract(epoch from (coalesce(time_entries."end", CAST(? AS timestamp)) - time_entries.start)))) as seconds'.
            ' from time_entries'.
            ' join (values '.implode(', ', $values).') as member_timezones(member_id, timezone, shift) on member_timezones.member_id = time_entries.member_id'.
            ' where time_entries.start >= CAST(? AS timestamp) and time_entries.start < CAST(? AS timestamp)'.
            ' and time_entries.type <> ?';
        $allBindings = [
            Carbon::now('UTC')->toDateTimeString(),
            ...$bindings,
            $rangeStart->toDateTimeString(),
            $rangeEnd->toDateTimeString(),
            TimeEntryType::Break->value,
        ];
        if ($project !== null) {
            $sql .= ' and time_entries.project_id = CAST(? AS uuid)';
            $allBindings[] = $project->getKey();
        } elseif (! $byProject) {
            $sql .= ' and not exists (select 1 from project_allocations where project_allocations.project_id = time_entries.project_id and project_allocations.member_id = time_entries.member_id)';
        }
        $sql .= $byProject
            ? ' group by time_entries.member_id, time_entries.project_id, week_key'
            : ' group by time_entries.member_id, week_key';

        $rows = DB::select($sql, $allBindings);

        $wanted = array_flip($weekKeys);
        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, project_id: string|null, week_key: string, seconds: int|string|float|null} $row */
            if (! isset($wanted[$row->week_key])) {
                continue;
            }
            $result[] = [
                'member_id' => $row->member_id,
                'project_id' => $row->project_id,
                'week_key' => $row->week_key,
                'seconds' => (int) $row->seconds,
            ];
        }

        return $result;
    }
}
