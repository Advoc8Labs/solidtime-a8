<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\V1\ProjectShortcut\PinnedProjectStoreRequest;
use App\Http\Resources\V1\ProjectShortcut\ProjectShortcutsResource;
use App\Models\Organization;
use App\Models\PinnedProject;
use App\Models\Project;
use App\Service\Dto\ProjectShortcutsDto;
use App\Service\ProjectShortcutService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Shortcuts at the top of the project picker. They are personal: a member only ever sees and changes their own.
 */
class ProjectShortcutController extends Controller
{
    /**
     * Get my project shortcuts
     *
     * The projects the current member pinned and the projects they tracked time on lately.
     * Only contains projects the member can track time on.
     *
     * @throws AuthorizationException
     *
     * @operationId getProjectShortcuts
     */
    public function index(Organization $organization, ProjectShortcutService $shortcutService): ProjectShortcutsResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');

        return $this->shortcuts($organization, $shortcutService);
    }

    /**
     * Pin a project
     *
     * Pins a project to the top of the project picker of the current member. Pinning a pinned project changes nothing.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId pinProject
     */
    public function store(Organization $organization, PinnedProjectStoreRequest $request, ProjectShortcutService $shortcutService): ProjectShortcutsResource
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        $member = $this->member($organization);

        $project = Project::query()->whereBelongsTo($organization, 'organization')->find($request->getProjectId());
        if ($project === null || ! $shortcutService->canSeeProject($member, $project)) {
            throw ValidationException::withMessages([
                'project_id' => [__('validation.exists', ['attribute' => 'project id'])],
            ]);
        }

        PinnedProject::query()->firstOrCreate([
            'member_id' => $member->getKey(),
            'project_id' => $project->getKey(),
            // A8: a project pin, pins of a task are made in the time suggestions panel
            'task_id' => null,
        ], [
            'organization_id' => $organization->getKey(),
        ]);

        return $this->shortcuts($organization, $shortcutService);
    }

    /**
     * Unpin a project
     *
     * Removes the project from the pinned projects of the current member. Unpinning a project that is not pinned changes nothing.
     *
     * @throws AuthorizationException
     *
     * @operationId unpinProject
     */
    public function destroy(Organization $organization, Project $project): JsonResponse
    {
        $this->checkPermission($organization, 'time-entries:create:own');
        if ($project->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Project does not belong to organization');
        }
        $member = $this->member($organization);

        PinnedProject::query()
            ->whereBelongsTo($member, 'member')
            ->whereBelongsTo($project, 'project')
            ->whereNull('task_id')
            ->delete();

        return response()->json(null, 204);
    }

    private function shortcuts(Organization $organization, ProjectShortcutService $shortcutService): ProjectShortcutsResource
    {
        $member = $this->member($organization);

        return new ProjectShortcutsResource(new ProjectShortcutsDto(
            pinnedProjectIds: $shortcutService->pinnedProjectIds($member),
            recentProjectIds: $shortcutService->recentProjectIds($member),
        ));
    }
}
