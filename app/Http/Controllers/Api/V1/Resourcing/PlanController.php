<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Http\Requests\V1\Resourcing\PlanCellsRequest;
use App\Http\Requests\V1\Resourcing\PlanShiftRequest;
use App\Http\Requests\V1\Resourcing\PlanShowRequest;
use App\Http\Requests\V1\Resourcing\PlanUpdateRequest;
use App\Http\Resources\V1\Resourcing\PlanLineCollection;
use App\Http\Resources\V1\Resourcing\PlanProjectResource;
use App\Http\Resources\V1\Resourcing\PlanResource;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\PlanVersionService;
use App\Service\Resourcing\WeekService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanController extends ResourcingController
{
    /**
     * Get project plan
     *
     * Lines of the plan with all their planned weeks, and for the visible weeks: capacity and load of every planned
     * person, and the tracked time per line. Members with only the resourcing:view:own permission see only their own line.
     * Money fields are only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getProjectPlan
     */
    public function show(
        Organization $organization,
        Project $project,
        PlanShowRequest $request,
        CapacityService $capacityService,
        LoadService $loadService,
        AllocationService $allocationService,
        WeekService $weekService,
        PlanVersionService $planVersionService,
    ): PlanResource {
        $this->checkAnyPermission($organization, ['resourcing:view:all', 'resourcing:view:own']);
        $this->checkProjectBelongsToOrganization($organization, $project);

        $onlyMemberId = null;
        if (! $this->hasPermission($organization, 'resourcing:view:all')) {
            $onlyMemberId = $this->member($organization)->getKey();
            $visible = Project::query()
                ->whereKey($project->getKey())
                ->visibleByEmployee($this->user())
                ->exists();
            if (! $visible) {
                throw new AuthorizationException;
            }
        }

        $weekKeys = $this->visibleWeeks($project, $request, $weekService);
        $lines = $this->loadLines($project, null, $onlyMemberId);

        /** @var array<string, Member> $members */
        $members = [];
        foreach ($lines as $line) {
            if ($line->member !== null) {
                $members[$line->member->getKey()] = $line->member;
            }
        }
        $members = array_values($members);

        $showCosts = $this->canSeeCosts($organization);
        $latestVersion = $project->planVersions()
            ->with('createdBy.user')
            ->orderByDesc('number')
            ->first();
        $unsavedChangeCount = null;
        if ($latestVersion !== null) {
            // Employees only have their own line loaded, the count is about the whole plan
            $liveSnapshot = $onlyMemberId === null
                ? $planVersionService->snapshotOfLines($lines)
                : $planVersionService->snapshotOf($project);
            $unsavedChangeCount = $planVersionService->diff($planVersionService->snapshot($latestVersion), $liveSnapshot)->changeCount();
        }

        return new PlanResource(
            $project,
            $lines,
            $weekKeys,
            $members,
            $capacityService->capacitiesFor($members, $weekKeys),
            $loadService->loadFor($members, $weekKeys),
            $loadService->actualSecondsOnProject($project, $members, $weekKeys),
            $latestVersion,
            $showCosts,
            $showCosts ? $allocationService->billRates($organization, $project, $lines) : [],
            $unsavedChangeCount,
        );
    }

    /**
     * Update project plan
     *
     * Sets the plan window of the project and the stage of the plan (none or estimate).
     * An approved plan is changed with plan versions.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId updateProjectPlan
     */
    public function update(Organization $organization, Project $project, PlanUpdateRequest $request): PlanProjectResource
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        if ($request->has('plan_status') && $project->plan_status === PlanStatus::Approved) {
            throw ValidationException::withMessages(['plan_status' => ['The stage of an approved plan can not be changed here.']]);
        }
        if ($request->has('starts_on')) {
            $project->starts_on = $request->getStartsOn();
        }
        if ($request->has('ends_on')) {
            $project->ends_on = $request->getEndsOn();
        }
        if ($project->starts_on !== null && $project->ends_on !== null && $project->ends_on->lt($project->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => ['The end of the plan has to be after its start.']]);
        }
        if ($request->has('plan_status')) {
            $project->plan_status = $request->getPlanStatus();
        }
        DB::transaction(function () use ($project): void {
            $project->save();
        });

        return new PlanProjectResource($project);
    }

    /**
     * Update plan cells
     *
     * Sets many cells (planned seconds of a line in a week) at once, for typing, filling a selection and undo.
     * A cell with 0 seconds is removed. Returns the changed lines with all their weeks and new totals.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId upsertPlanCells
     */
    public function cells(Organization $organization, Project $project, PlanCellsRequest $request, AllocationService $allocationService): PlanLineCollection
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $allocationIds = $allocationService->upsertCells($project, $request->getCells());

        return $this->lineCollection($organization, $project, $this->loadLines($project, $allocationIds), $allocationService);
    }

    /**
     * Shift project plan
     *
     * Moves every line of the plan, and the plan window of the project, by a number of weeks.
     * Returns all lines, and the project in "project".
     *
     * @throws AuthorizationException
     *
     * @operationId shiftProjectPlan
     */
    public function shift(Organization $organization, Project $project, PlanShiftRequest $request, AllocationService $allocationService): PlanLineCollection
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $allocationService->shiftProject($project, $request->getWeeks());

        return $this->lineCollection($organization, $project, $this->loadLines($project), $allocationService)
            ->additional(['project' => (new PlanProjectResource($project))->toArray($request)]);
    }

    /**
     * Visible weeks: from the requested range, else the project window, else 12 weeks from the current week.
     *
     * @return list<string>
     */
    private function visibleWeeks(Project $project, PlanShowRequest $request, WeekService $weekService): array
    {
        $from = $request->getFrom() ?? $project->starts_on ?? Carbon::now('UTC');
        $to = $request->getTo() ?? ($request->getFrom() === null ? $project->ends_on : null);
        if ($to === null || $to->lt($from)) {
            $to = $from->copy()->addWeeks(11);
        }

        return array_slice($weekService->weekKeysBetween($from, $to), 0, PlanShowRequest::MAX_WEEKS);
    }
}
