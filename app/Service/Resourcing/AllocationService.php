<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Writes to the plan of a project: plan lines (allocations) and their weekly cells.
 * Every public method runs in one database transaction. Cells with 0 seconds are deleted, never stored.
 */
class AllocationService
{
    private const int INSERT_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly WeekService $weekService,
    ) {}

    /**
     * Adds a line for a person or for a role. A person who is not a member of the project yet becomes one.
     * With a total, the total is spread evenly over the weeks from $from to $to (default: the project window).
     *
     * @throws ValidationException
     */
    public function addLine(
        Project $project,
        ?Member $member,
        ?string $roleLabel,
        bool $isTentative = false,
        ?string $note = null,
        ?int $totalSeconds = null,
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
    ): ProjectAllocation {
        if ($member === null && ($roleLabel === null || $roleLabel === '')) {
            throw ValidationException::withMessages(['role_label' => ['A line needs a member or a role.']]);
        }

        return $this->withUniqueMemberCheck(function () use ($project, $member, $roleLabel, $isTentative, $note, $totalSeconds, $from, $to): ProjectAllocation {
            if ($member !== null) {
                $this->assertMemberHasNoLine($project, $member);
                $this->ensureProjectMember($project, $member);
            }

            $allocation = new ProjectAllocation;
            $allocation->organization_id = $project->organization_id;
            $allocation->project_id = $project->getKey();
            $allocation->member_id = $member?->getKey();
            $allocation->role_label = $roleLabel === '' ? null : $roleLabel;
            $allocation->is_tentative = $isTentative;
            $allocation->note = $note;
            $allocation->sort_order = $this->nextSortOrder($project);
            $allocation->save();

            if ($totalSeconds !== null) {
                $weekKeys = $this->weekKeysOfRange($project, $from, $to);
                $this->replaceWeeks([$allocation->getKey() => $this->weekService->evenSplitOverWeeks($totalSeconds, $weekKeys)]);
            }

            return $allocation;
        });
    }

    /**
     * Assigns the line to a person (e.g. a role line to the person who will do it).
     * A person who is not a member of the project yet becomes one.
     *
     * @throws ValidationException
     */
    public function assignMember(ProjectAllocation $allocation, Member $member): void
    {
        if ($allocation->member_id === $member->getKey()) {
            return;
        }
        $this->withUniqueMemberCheck(function () use ($allocation, $member): void {
            $this->assertMemberHasNoLine($allocation->project, $member);
            $this->ensureProjectMember($allocation->project, $member);
            $allocation->member_id = $member->getKey();
            $allocation->save();
            $allocation->unsetRelation('member');
        });
    }

    /**
     * Sets the total of a line: spreads it evenly over the weeks that have planned time,
     * or over the project window if the line has no planned time yet.
     *
     * @throws ValidationException
     */
    public function setTotal(ProjectAllocation $allocation, int $totalSeconds): void
    {
        DB::transaction(function () use ($allocation, $totalSeconds): void {
            $weekKeys = array_keys($this->weeksOf([$allocation->getKey()])[$allocation->getKey()] ?? []);
            if (count($weekKeys) === 0) {
                if ($totalSeconds === 0) {
                    return;
                }
                $weekKeys = $this->weekKeysOfRange($allocation->project, null, null);
            }
            $this->replaceWeeks([$allocation->getKey() => $this->weekService->evenSplitOverWeeks($totalSeconds, $weekKeys)]);
        });
    }

    /**
     * Sets cells of lines of the project, cells not in the list are not changed. A cell with 0 seconds is deleted.
     * The same cell can be in the list more than once, the last one wins. Needs a fixed number of queries.
     *
     * @param  list<array{allocation_id: string, week_start: string, seconds: int}>  $cells
     * @return list<string> IDs of the changed lines
     *
     * @throws ValidationException
     */
    public function upsertCells(Project $project, array $cells): array
    {
        $byKey = [];
        foreach ($cells as $cell) {
            $weekKey = $this->weekService->weekKey(Carbon::parse($cell['week_start'], 'UTC'));
            if ($weekKey !== Carbon::parse($cell['week_start'], 'UTC')->format(WeekService::DATE_FORMAT)) {
                throw ValidationException::withMessages(['cells' => ['Weeks have to start on a monday.']]);
            }
            $byKey[$cell['allocation_id'].'|'.$weekKey] = [
                'allocation_id' => $cell['allocation_id'],
                'week_start' => $weekKey,
                'seconds' => $cell['seconds'],
            ];
        }
        if (count($byKey) === 0) {
            return [];
        }
        $allocationIds = array_values(array_unique(array_column($byKey, 'allocation_id')));

        return DB::transaction(function () use ($project, $byKey, $allocationIds): array {
            $found = ProjectAllocation::query()
                ->whereBelongsTo($project, 'project')
                ->whereIn('id', $allocationIds)
                ->lockForUpdate()
                ->pluck('id')
                ->all();
            if (count($found) !== count($allocationIds)) {
                throw ValidationException::withMessages(['cells' => ['Every cell has to belong to a line of this project.']]);
            }

            $now = Carbon::now()->toDateTimeString();
            $upserts = [];
            $deletes = [];
            foreach ($byKey as $cell) {
                if ($cell['seconds'] > 0) {
                    $upserts[] = [
                        'id' => (string) Uuid::uuid4(),
                        'allocation_id' => $cell['allocation_id'],
                        'week_start' => $cell['week_start'],
                        'seconds' => $cell['seconds'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } else {
                    $deletes[] = $cell;
                }
            }
            foreach (array_chunk($upserts, self::INSERT_CHUNK_SIZE) as $chunk) {
                AllocationWeek::query()->upsert($chunk, ['allocation_id', 'week_start'], ['seconds', 'updated_at']);
            }
            if (count($deletes) > 0) {
                AllocationWeek::query()
                    ->where(function (Builder $builder) use ($deletes): void {
                        foreach ($deletes as $cell) {
                            $builder->orWhere(function (Builder $builder) use ($cell): void {
                                $builder->where('allocation_id', '=', $cell['allocation_id'])
                                    ->where('week_start', '=', $cell['week_start']);
                            });
                        }
                    })
                    ->delete();
            }

            return $allocationIds;
        });
    }

    /**
     * Moves all planned time of the line by a number of weeks (negative: earlier). The total does not change.
     */
    public function shift(ProjectAllocation $allocation, int $weeks): void
    {
        DB::transaction(function () use ($allocation, $weeks): void {
            $current = $this->weeksOf([$allocation->getKey()]);
            $this->replaceWeeks($this->shiftedWeeks($current, $weeks), [$allocation->getKey()]);
        });
    }

    /**
     * Spreads the total of the line evenly from $startsOn (default: the first planned week, or the project start)
     * to $endsOn. The total does not change.
     *
     * @throws ValidationException
     */
    public function stretch(ProjectAllocation $allocation, CarbonInterface $endsOn, ?CarbonInterface $startsOn = null): void
    {
        DB::transaction(function () use ($allocation, $endsOn, $startsOn): void {
            $current = $this->weeksOf([$allocation->getKey()])[$allocation->getKey()] ?? [];
            $total = array_sum($current);
            if ($startsOn === null) {
                $firstWeek = array_key_first($current);
                $startsOn = $firstWeek !== null ? Carbon::parse($firstWeek, 'UTC') : $allocation->project->starts_on;
            }
            if ($startsOn === null) {
                throw ValidationException::withMessages(['starts_on' => ['The line has no planned time and the project has no start date.']]);
            }
            if ($this->weekService->mondayOf($endsOn)->lt($this->weekService->mondayOf($startsOn))) {
                throw ValidationException::withMessages(['ends_on' => ['The end has to be after the start of the line.']]);
            }
            $weekKeys = $this->weekService->weekKeysBetween($startsOn, $endsOn);
            $this->replaceWeeks([$allocation->getKey() => $this->weekService->evenSplitOverWeeks($total, $weekKeys)]);
        });
    }

    /**
     * Evens out the line: spreads its total evenly from its first to its last planned week.
     */
    public function spread(ProjectAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $current = $this->weeksOf([$allocation->getKey()])[$allocation->getKey()] ?? [];
            $firstWeek = array_key_first($current);
            $lastWeek = array_key_last($current);
            if ($firstWeek === null || $lastWeek === null) {
                return;
            }
            $weekKeys = $this->weekService->weekKeysBetween(Carbon::parse($firstWeek, 'UTC'), Carbon::parse($lastWeek, 'UTC'));
            $this->replaceWeeks([$allocation->getKey() => $this->weekService->evenSplitOverWeeks(array_sum($current), $weekKeys)]);
        });
    }

    /**
     * Moves a share of the planned time of every week of the line to another person or a new role line.
     * If the person already has a line on the project, the time is added to that line.
     * The moved time per week is rounded down to whole minutes, the sum of both lines stays the same.
     *
     * @param  int  $percent  Share of the time that moves, 1 to 99
     * @return array{0: ProjectAllocation, 1: ProjectAllocation} The original line and the line that got the time
     *
     * @throws ValidationException
     */
    public function split(ProjectAllocation $allocation, int $percent, ?Member $member, ?string $roleLabel): array
    {
        if ($member !== null && $allocation->member_id === $member->getKey()) {
            throw ValidationException::withMessages(['member_id' => ['The line can not be split to the same person.']]);
        }

        return DB::transaction(function () use ($allocation, $percent, $member, $roleLabel): array {
            $project = $allocation->project;
            $target = $member !== null
                ? ProjectAllocation::query()->whereBelongsTo($project, 'project')->where('member_id', '=', $member->getKey())->first()
                : null;
            if ($target === null) {
                $target = $this->addLine($project, $member, $member === null ? $roleLabel : null, $allocation->is_tentative);
            }

            $weeks = $this->weeksOf([$allocation->getKey(), $target->getKey()]);
            $source = $weeks[$allocation->getKey()] ?? [];
            $targetWeeks = $weeks[$target->getKey()] ?? [];
            foreach ($source as $weekKey => $seconds) {
                $moved = intdiv(intdiv($seconds * $percent, 100), 60) * 60;
                $source[$weekKey] = $seconds - $moved;
                $targetWeeks[$weekKey] = ($targetWeeks[$weekKey] ?? 0) + $moved;
            }
            $this->replaceWeeks([
                $allocation->getKey() => $source,
                $target->getKey() => $targetWeeks,
            ]);

            return [$allocation, $target];
        });
    }

    /**
     * Moves the whole plan of the project, and the project window, by a number of weeks.
     *
     * @return list<string> IDs of all lines of the project
     */
    public function shiftProject(Project $project, int $weeks): array
    {
        return DB::transaction(function () use ($project, $weeks): array {
            if ($project->starts_on !== null) {
                $project->starts_on = $project->starts_on->copy()->addWeeks($weeks);
            }
            if ($project->ends_on !== null) {
                $project->ends_on = $project->ends_on->copy()->addWeeks($weeks);
            }
            $project->save();

            /** @var list<string> $allocationIds */
            $allocationIds = ProjectAllocation::query()
                ->whereBelongsTo($project, 'project')
                ->pluck('id')
                ->all();
            if (count($allocationIds) > 0) {
                $this->replaceWeeks($this->shiftedWeeks($this->weeksOf($allocationIds), $weeks), $allocationIds);
            }

            return $allocationIds;
        });
    }

    /**
     * Removes a line with its cells. The person stays a member of the project.
     */
    public function removeLine(ProjectAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $allocation->delete();
        });
    }

    /**
     * Billable rate of each line that is planned for a person, with the same precedence as time entries:
     * project member, project, member, organization. Null if the project is not billable or for role lines.
     *
     * @param  Collection<int, ProjectAllocation>  $allocations  With member loaded
     * @return array<string, int|null> Keyed by allocation ID
     */
    public function billRates(Organization $organization, Project $project, Collection $allocations): array
    {
        $members = [];
        foreach ($allocations as $allocation) {
            if ($allocation->member !== null) {
                $members[] = $allocation->member;
            }
        }
        $memberRates = $this->billRatesOfMembers($organization, $project, $members);

        $rates = [];
        foreach ($allocations as $allocation) {
            $member = $allocation->member;
            $rates[$allocation->getKey()] = $member === null ? null : ($memberRates[$member->getKey()] ?? null);
        }

        return $rates;
    }

    /**
     * Billable rate of each member on the project, with the same precedence as time entries:
     * project member, project, member, organization. Null if the project is not billable. Needs at most one query.
     *
     * @param  iterable<Member>  $members
     * @return array<string, int|null> Keyed by member ID
     */
    public function billRatesOfMembers(Organization $organization, Project $project, iterable $members): array
    {
        /** @var array<string, Member> $memberList */
        $memberList = [];
        foreach ($members as $member) {
            $memberList[$member->getKey()] = $member;
        }
        $memberIds = array_keys($memberList);
        $projectMemberRates = count($memberIds) === 0 ? [] : ProjectMember::query()
            ->whereBelongsTo($project, 'project')
            ->whereIn('member_id', $memberIds)
            ->pluck('billable_rate', 'member_id')
            ->all();

        $rates = [];
        foreach ($memberList as $memberId => $member) {
            if (! $project->is_billable) {
                $rates[$memberId] = null;

                continue;
            }
            $rates[$memberId] = $projectMemberRates[$memberId]
                ?? $project->billable_rate
                ?? $member->billable_rate
                ?? $organization->billable_rate;
        }

        return $rates;
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws ValidationException
     */
    private function withUniqueMemberCheck(\Closure $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException) {
            // Another request added a line for the same person at the same time
            throw $this->memberAlreadyPlannedException();
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertMemberHasNoLine(Project $project, Member $member): void
    {
        $exists = ProjectAllocation::query()
            ->whereBelongsTo($project, 'project')
            ->where('member_id', '=', $member->getKey())
            ->exists();
        if ($exists) {
            throw $this->memberAlreadyPlannedException();
        }
    }

    private function memberAlreadyPlannedException(): ValidationException
    {
        return ValidationException::withMessages(['member_id' => ['This person already has a line in the plan of this project.']]);
    }

    /**
     * Makes the person a member of the project, if they are not yet. Placeholder members are skipped,
     * since they can not be added as project members (see ProjectMemberController).
     */
    private function ensureProjectMember(Project $project, Member $member): void
    {
        if ($member->user->is_placeholder) {
            return;
        }
        $exists = ProjectMember::query()
            ->whereBelongsTo($project, 'project')
            ->where('member_id', '=', $member->getKey())
            ->exists();
        if ($exists) {
            return;
        }
        $projectMember = new ProjectMember;
        $projectMember->billable_rate = null;
        $projectMember->member()->associate($member);
        $projectMember->user()->associate($member->user);
        $projectMember->project()->associate($project);
        $projectMember->save();
    }

    private function nextSortOrder(Project $project): int
    {
        $max = ProjectAllocation::query()->whereBelongsTo($project, 'project')->max('sort_order');

        return $max === null ? 0 : ((int) $max) + 1;
    }

    /**
     * Week keys from $from to $to, both default to the project window.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function weekKeysOfRange(Project $project, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $from ??= $project->starts_on;
        $to ??= $project->ends_on;
        if ($from === null || $to === null) {
            throw ValidationException::withMessages(['total_seconds' => ['A total needs a start and an end, either for the line or for the project.']]);
        }
        if ($this->weekService->mondayOf($to)->lt($this->weekService->mondayOf($from))) {
            throw ValidationException::withMessages(['ends_on' => ['The end has to be after the start.']]);
        }

        return $this->weekService->weekKeysBetween($from, $to);
    }

    /**
     * Planned seconds of the lines, sorted by week.
     *
     * @param  list<string>  $allocationIds
     * @return array<string, array<string, int>> Keyed by allocation ID, then by week key
     */
    private function weeksOf(array $allocationIds): array
    {
        $rows = AllocationWeek::query()
            ->whereIn('allocation_id', $allocationIds)
            ->orderBy('week_start')
            ->get(['allocation_id', 'week_start', 'seconds']);
        $weeks = [];
        foreach ($rows as $row) {
            $weeks[$row->allocation_id][$row->week_start->format(WeekService::DATE_FORMAT)] = $row->seconds;
        }

        return $weeks;
    }

    /**
     * @param  array<string, array<string, int>>  $weeks
     * @return array<string, array<string, int>>
     */
    private function shiftedWeeks(array $weeks, int $by): array
    {
        $shifted = [];
        foreach ($weeks as $allocationId => $allocationWeeks) {
            $shifted[$allocationId] = [];
            foreach ($allocationWeeks as $weekKey => $seconds) {
                $shifted[$allocationId][Carbon::parse($weekKey, 'UTC')->addWeeks($by)->format(WeekService::DATE_FORMAT)] = $seconds;
            }
        }

        return $shifted;
    }

    /**
     * Replaces all cells of the lines. Lines in $alsoClear lose all their cells even if they are not in $weeks.
     *
     * @param  array<string, array<string, int>>  $weeks  Keyed by allocation ID, then by week key
     * @param  list<string>  $alsoClear
     */
    private function replaceWeeks(array $weeks, array $alsoClear = []): void
    {
        $allocationIds = array_values(array_unique([...array_map('strval', array_keys($weeks)), ...$alsoClear]));
        if (count($allocationIds) === 0) {
            return;
        }
        AllocationWeek::query()->whereIn('allocation_id', $allocationIds)->delete();

        $now = Carbon::now()->toDateTimeString();
        $rows = [];
        foreach ($weeks as $allocationId => $allocationWeeks) {
            foreach ($allocationWeeks as $weekKey => $seconds) {
                if ($seconds <= 0) {
                    continue;
                }
                $rows[] = [
                    'id' => (string) Uuid::uuid4(),
                    'allocation_id' => (string) $allocationId,
                    'week_start' => $weekKey,
                    'seconds' => $seconds,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            AllocationWeek::query()->insert($chunk);
        }
    }
}
