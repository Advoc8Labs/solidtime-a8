<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\PlanVersionShowRequest;
use App\Http\Requests\V1\Resourcing\PlanVersionStoreRequest;
use App\Http\Requests\V1\Resourcing\PlanVersionUpdateRequest;
use App\Http\Resources\V1\Resourcing\PlanLineCollection;
use App\Http\Resources\V1\Resourcing\PlanProjectResource;
use App\Http\Resources\V1\Resourcing\PlanVersionCollection;
use App\Http\Resources\V1\Resourcing\PlanVersionDetailResource;
use App\Http\Resources\V1\Resourcing\PlanVersionResource;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanVersionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PlanVersionController extends ResourcingController
{
    /**
     * Approve project plan
     *
     * Saves the current plan as the approved baseline (version 0) and sets the plan status to approved.
     * Later edits are saved as numbered changes. Fails if the plan is already approved.
     * Returns the new version, and the project in "project".
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId approveProjectPlan
     */
    public function approve(Organization $organization, Project $project, Request $request, PlanVersionService $planVersionService): JsonResponse
    {
        $this->checkPermission($organization, 'resourcing:approve', $project);

        $version = $planVersionService->approve($project, $this->member($organization));

        return $this->versionResource($organization, $version)
            ->additional(['project' => (new PlanProjectResource($project))->toArray($request)])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Save plan change
     *
     * Saves the unsaved changes of an approved plan as the next numbered change, with a reason and the client sign-off.
     * Fails if the plan is not approved or has no unsaved changes.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId createPlanVersion
     */
    public function store(Organization $organization, Project $project, PlanVersionStoreRequest $request, PlanVersionService $planVersionService): JsonResponse
    {
        $this->checkPermission($organization, 'resourcing:approve', $project);

        $version = $planVersionService->saveChange(
            $project,
            $this->member($organization),
            $request->getReason(),
            $request->getClientSignoff(),
        );

        return $this->versionResource($organization, $version)
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Get plan versions
     *
     * All saved versions of the plan, newest first, without their snapshots.
     * Money fields are only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanVersions
     */
    public function index(Organization $organization, Project $project): PlanVersionCollection
    {
        $this->checkPermission($organization, 'resourcing:view:all', $project);

        $versions = PlanVersion::query()
            ->whereBelongsTo($project, 'project')
            ->select([
                'id',
                'organization_id',
                'project_id',
                'number',
                'kind',
                'reason',
                'client_signoff',
                'total_seconds',
                'total_billable',
                'total_cost',
                'created_by_member_id',
                'created_at',
                'updated_at',
            ])
            ->with('createdBy.user')
            ->orderByDesc('number')
            ->get();

        return new PlanVersionCollection($versions, $this->canSeeCosts($organization));
    }

    /**
     * Get plan version
     *
     * One saved version with all its lines, and its differences to the previous version (the baseline is compared
     * to an empty plan). With compare=live, the differences from this version to the current plan instead.
     * Money fields are only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanVersion
     */
    public function show(Organization $organization, Project $project, PlanVersion $version, PlanVersionShowRequest $request, PlanVersionService $planVersionService): PlanVersionDetailResource
    {
        $this->checkPermission($organization, 'resourcing:view:all', $project);
        $this->checkVersionBelongsToOrganization($organization, $version);
        if ($version->project_id !== $project->getKey()) {
            throw new NotFoundHttpException('Plan version not found');
        }
        $version->load('createdBy.user');

        $snapshot = $planVersionService->snapshot($version);
        $previousVersion = $planVersionService->previousVersion($version);
        if ($request->getCompare() === PlanVersionShowRequest::COMPARE_LIVE) {
            $other = $planVersionService->snapshotOf($project);
            $diff = $planVersionService->diff($snapshot, $other);
        } else {
            $other = $previousVersion === null ? [] : $planVersionService->snapshot($previousVersion);
            $diff = $planVersionService->diff($other, $snapshot);
        }

        return new PlanVersionDetailResource(
            $version,
            $this->canSeeCosts($organization),
            $snapshot,
            $previousVersion,
            $request->getCompare(),
            $diff,
            $this->memberNames($organization, [
                ...array_column($snapshot, 'member_id'),
                ...array_column($other, 'member_id'),
            ]),
        );
    }

    /**
     * Update plan version
     *
     * Changes the client sign-off of a saved version. Nothing else of a version can change.
     *
     * @throws AuthorizationException
     *
     * @operationId updatePlanVersion
     */
    public function update(Organization $organization, PlanVersion $version, PlanVersionUpdateRequest $request): PlanVersionResource
    {
        $this->checkPermission($organization, 'resourcing:approve');
        $this->checkVersionBelongsToOrganization($organization, $version);

        $version->client_signoff = $request->getClientSignoff();
        DB::transaction(function () use ($version): void {
            $version->save();
        });

        return $this->versionResource($organization, $version);
    }

    /**
     * Revert project plan
     *
     * Discards the unsaved changes: sets the plan back to the latest saved version. Lines keep their IDs,
     * removed lines come back with their old IDs. Fails if the plan has no saved version.
     * Returns all lines, and the version the plan was set back to in "version".
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId revertProjectPlan
     */
    public function revert(
        Organization $organization,
        Project $project,
        Request $request,
        PlanVersionService $planVersionService,
        AllocationService $allocationService,
    ): PlanLineCollection {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $version = $planVersionService->revert($project);

        return $this->lineCollection($organization, $project, $this->loadLines($project), $allocationService)
            ->additional(['version' => $this->versionResource($organization, $version)->toArray($request)]);
    }

    /**
     * @throws AuthorizationException
     */
    private function checkVersionBelongsToOrganization(Organization $organization, PlanVersion $version): void
    {
        if ($version->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Plan version does not belong to organization');
        }
    }

    private function versionResource(Organization $organization, PlanVersion $version): PlanVersionResource
    {
        $version->loadMissing('createdBy.user');

        return new PlanVersionResource($version, $this->canSeeCosts($organization));
    }

    /**
     * Names of the members, for lines of snapshots. Members that were removed are left out.
     *
     * @param  array<int, string|null>  $memberIds
     * @return array<string, string>
     */
    private function memberNames(Organization $organization, array $memberIds): array
    {
        $memberIds = array_values(array_unique(array_filter($memberIds, fn (?string $id): bool => $id !== null)));
        if (count($memberIds) === 0) {
            return [];
        }

        $names = [];
        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', $memberIds)
            ->with('user')
            ->get();
        foreach ($members as $member) {
            $names[$member->id] = $member->user->name;
        }

        return $names;
    }
}
