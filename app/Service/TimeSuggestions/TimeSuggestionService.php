<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimeSuggestionPin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A8: the suggestions panel of the calendar and timesheet: pinned, scheduled (resourcing plan) and recent
 * project + task combinations of one member. Something that is pinned is not repeated under scheduled or recent.
 */
class TimeSuggestionService
{
    public const int MAX_PINS = 25;

    public const int RECENT_DAYS = 30;

    public const int MAX_RECENT = 10;

    /**
     * @param  string  $weekKey  Monday of the week (Y-m-d) for the scheduled lines
     */
    public function forMember(Member $member, bool $canViewAllProjects, string $weekKey): TimeSuggestions
    {
        $pinned = $this->pinned($member, $canViewAllProjects);
        $pinnedKeys = [];
        foreach ($pinned as $suggestion) {
            $pinnedKeys[$suggestion->key()] = true;
        }

        $scheduled = array_values(array_filter(
            $this->scheduled($member, $canViewAllProjects, $weekKey),
            fn (TimeSuggestion $suggestion): bool => ! isset($pinnedKeys[$suggestion->key()])
        ));
        $recent = array_slice(array_values(array_filter(
            $this->recent($member, $canViewAllProjects),
            fn (TimeSuggestion $suggestion): bool => ! isset($pinnedKeys[$suggestion->key()])
        )), 0, self::MAX_RECENT);

        return new TimeSuggestions($weekKey, $pinned, $scheduled, $recent);
    }

    /**
     * Of the given projects, the IDs of the ones the member can track time to: in the organization, not archived and
     * visible to the member.
     *
     * @param  array<int, string>  $projectIds
     * @return list<string>
     */
    public function usableProjectIds(Member $member, bool $canViewAllProjects, array $projectIds): array
    {
        if (count($projectIds) === 0) {
            return [];
        }
        $query = Project::query()
            ->whereBelongsTo($member->organization, 'organization')
            ->whereIn('id', array_values(array_unique($projectIds)))
            ->whereNull('archived_at');
        if (! $canViewAllProjects) {
            $query->visibleByEmployee($member->user);
        }

        /** @var list<string> $ids */
        $ids = $query->pluck('id')->all();

        return $ids;
    }

    /**
     * @return list<TimeSuggestion>
     */
    private function pinned(Member $member, bool $canViewAllProjects): array
    {
        $pins = TimeSuggestionPin::query()
            ->whereBelongsTo($member, 'member')
            ->with(['project.client', 'task'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $usable = array_flip($this->usableProjectIds($member, $canViewAllProjects, $pins->pluck('project_id')->all()));

        $result = [];
        foreach ($pins as $pin) {
            if (! isset($usable[$pin->project_id]) || $pin->task?->done_at !== null) {
                continue;
            }
            $result[] = $this->suggestion($pin->project, $pin->task, pinId: $pin->getKey());
        }

        return $result;
    }

    /**
     * Plan lines of the member with planned time in the week, most planned time first.
     *
     * @return list<TimeSuggestion>
     */
    private function scheduled(Member $member, bool $canViewAllProjects, string $weekKey): array
    {
        $planned = DB::table('allocation_weeks')
            ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
            ->where('project_allocations.member_id', '=', $member->getKey())
            ->where('project_allocations.organization_id', '=', $member->organization_id)
            ->where('allocation_weeks.week_start', '=', $weekKey)
            ->where('allocation_weeks.seconds', '>', 0)
            ->pluck('allocation_weeks.seconds', 'allocation_weeks.allocation_id')
            ->all();
        if (count($planned) === 0) {
            return [];
        }
        $allocations = ProjectAllocation::query()
            ->whereIn('id', array_keys($planned))
            ->with(['project.client'])
            ->get();
        $usable = array_flip($this->usableProjectIds($member, $canViewAllProjects, $allocations->pluck('project_id')->all()));

        $result = [];
        foreach ($allocations as $allocation) {
            if (! isset($usable[$allocation->project_id])) {
                continue;
            }
            $result[] = $this->suggestion(
                $allocation->project,
                null,
                roleLabel: $allocation->role_label,
                plannedSeconds: (int) $planned[$allocation->getKey()],
            );
        }
        usort($result, fn (TimeSuggestion $a, TimeSuggestion $b): int => [$b->plannedSeconds, $a->projectName, $a->projectId]
            <=> [$a->plannedSeconds, $b->projectName, $b->projectId]);

        // One plan line per person and project, but stay safe against duplicates
        $unique = [];
        foreach ($result as $suggestion) {
            $unique[$suggestion->key()] ??= $suggestion;
        }

        return array_values($unique);
    }

    /**
     * Project + task combinations the member tracked time to in the last RECENT_DAYS days, most recent first.
     *
     * @return list<TimeSuggestion>
     */
    private function recent(Member $member, bool $canViewAllProjects): array
    {
        $rows = TimeEntry::query()
            ->whereBelongsTo($member, 'member')
            ->where('organization_id', '=', $member->organization_id)
            ->where('type', '=', TimeEntryType::Work->value)
            ->whereNotNull('project_id')
            ->where('start', '>=', Carbon::now()->subDays(self::RECENT_DAYS))
            ->groupBy('project_id', 'task_id')
            ->selectRaw('project_id, task_id, max(start) as last_start')
            ->orderByDesc('last_start')
            // Room for pinned, archived and done combinations that are filtered out
            ->limit(self::MAX_RECENT + self::MAX_PINS + 15)
            ->toBase()
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $usable = array_flip($this->usableProjectIds($member, $canViewAllProjects, $rows->pluck('project_id')->all()));
        $projects = Project::query()->whereIn('id', array_keys($usable))->with('client')->get()->keyBy('id');
        $tasks = Task::query()->whereIn('id', $rows->pluck('task_id')->filter()->unique()->values()->all())->get()->keyBy('id');

        $result = [];
        foreach ($rows as $row) {
            /** @var object{project_id: string, task_id: string|null, last_start: string} $row */
            $project = $projects->get($row->project_id);
            $task = $row->task_id === null ? null : $tasks->get($row->task_id);
            if ($project === null || ($row->task_id !== null && ($task === null || $task->done_at !== null))) {
                continue;
            }
            $result[] = $this->suggestion($project, $task, lastTrackedAt: Carbon::parse($row->last_start, 'UTC')->toIso8601ZuluString());
        }

        return $result;
    }

    private function suggestion(
        Project $project,
        ?Task $task,
        ?string $pinId = null,
        ?string $roleLabel = null,
        ?int $plannedSeconds = null,
        ?string $lastTrackedAt = null,
    ): TimeSuggestion {
        return new TimeSuggestion(
            $project->getKey(),
            $project->name,
            $project->color,
            $project->client_id,
            $project->client?->name,
            $task?->getKey(),
            $task?->name,
            $pinId,
            $roleLabel,
            $plannedSeconds,
            $lastTrackedAt,
        );
    }
}
