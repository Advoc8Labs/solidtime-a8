<?php

declare(strict_types=1);

namespace App\Service;

use App\Models\Member;
use App\Models\Organization;
use App\Models\PinnedProject;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Shortcuts at the top of the project picker of a member: the projects they pinned and the projects they tracked recently.
 * Only projects the member can still track time on are returned (not archived, visible to the member).
 */
class ProjectShortcutService
{
    /**
     * How many recently tracked projects are returned.
     */
    public const int RECENT_LIMIT = 5;

    /**
     * How far back time entries count as recent.
     */
    public const int RECENT_DAYS = 30;

    public function __construct(
        private readonly PermissionStore $permissionStore,
    ) {}

    /**
     * Pinned projects, in the order they were pinned.
     *
     * @return array<int, string> Project IDs
     */
    public function pinnedProjectIds(Member $member): array
    {
        $pinned = PinnedProject::query()
            ->whereBelongsTo($member, 'member')
            // A8: pins of a task only show in the time suggestions panel
            ->whereNull('task_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('project_id')
            ->all();

        return $this->onlyTrackable($member, $pinned);
    }

    /**
     * Projects the member tracked time on lately, the most recent first.
     *
     * @return array<int, string> Project IDs
     */
    public function recentProjectIds(Member $member): array
    {
        $recent = TimeEntry::query()
            ->whereBelongsTo($member, 'member')
            ->where('organization_id', '=', $member->organization_id)
            ->whereNotNull('project_id')
            ->where('start', '>=', Carbon::now()->subDays(self::RECENT_DAYS))
            ->groupBy('project_id')
            ->orderByRaw('max(start) desc')
            ->orderBy('project_id')
            // Some extra rows, archived or hidden projects are dropped afterwards
            ->limit(self::RECENT_LIMIT * 3)
            ->pluck('project_id')
            ->all();

        return array_slice($this->onlyTrackable($member, $recent), 0, self::RECENT_LIMIT);
    }

    /**
     * Whether the member is allowed to see the project, the same rule as the project list.
     */
    public function canSeeProject(Member $member, Project $project): bool
    {
        if ($project->organization_id !== $member->organization_id) {
            return false;
        }

        return $this->visibleQuery($member)->whereKey($project->getKey())->exists();
    }

    /**
     * @param  array<int, string>  $projectIds
     * @return array<int, string> The given project IDs that are trackable, in the given order
     */
    private function onlyTrackable(Member $member, array $projectIds): array
    {
        if (count($projectIds) === 0) {
            return [];
        }
        $trackable = $this->visibleQuery($member)
            ->whereIn('id', $projectIds)
            ->whereNull('archived_at')
            ->pluck('id')
            ->flip();

        return array_values(array_filter($projectIds, fn (string $projectId): bool => $trackable->has($projectId)));
    }

    /**
     * @return Builder<Project>
     */
    private function visibleQuery(Member $member): Builder
    {
        /** @var Organization $organization */
        $organization = $member->organization;
        /** @var User $user */
        $user = $member->user;
        $query = Project::query()->whereBelongsTo($organization, 'organization');
        if (! $this->permissionStore->userHas($organization, $user, 'projects:view:all')) {
            $query->visibleByEmployee($user);
        }

        return $query;
    }
}
