<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\AllocationShiftRequest;
use App\Http\Requests\V1\Resourcing\AllocationSplitRequest;
use App\Http\Requests\V1\Resourcing\AllocationStoreRequest;
use App\Http\Requests\V1\Resourcing\AllocationStretchRequest;
use App\Http\Requests\V1\Resourcing\AllocationUpdateRequest;
use App\Http\Resources\V1\Resourcing\PlanLineCollection;
use App\Http\Resources\V1\Resourcing\PlanLineResource;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Resourcing\AllocationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AllocationController extends ResourcingController
{
    /**
     * Create plan line
     *
     * Adds a line for a person or for a role to the plan. A person who is not a member of the project yet becomes one.
     * A person can only have one line per project. With total_seconds, the total is spread evenly over the weeks
     * from starts_on to ends_on (default: the plan window of the project).
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId createAllocation
     */
    public function store(Organization $organization, Project $project, AllocationStoreRequest $request, AllocationService $allocationService): JsonResponse
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $memberId = $request->getMemberId();
        $member = $memberId !== null ? Member::query()->findOrFail($memberId) : null;
        $allocation = $allocationService->addLine(
            $project,
            $member,
            $request->getRoleLabel(),
            $request->getIsTentative(),
            $request->getNote(),
            $request->getTotalSeconds(),
            $request->getStartsOn(),
            $request->getEndsOn(),
        );

        return $this->lineResource($organization, $allocation, $allocationService)
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update plan line
     *
     * Changes the note or the tentative flag, assigns the line to a person, or sets a new total that is spread
     * evenly over the weeks that have planned time (or the plan window of the project if there are none).
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId updateAllocation
     */
    public function update(Organization $organization, ProjectAllocation $allocation, AllocationUpdateRequest $request, AllocationService $allocationService): PlanLineResource
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        DB::transaction(function () use ($allocation, $request, $allocationService): void {
            if ($request->has('member_id')) {
                $allocationService->assignMember($allocation, Member::query()->findOrFail($request->getMemberId()));
            }
            if ($request->has('role_label')) {
                $allocation->role_label = $request->getRoleLabel();
            }
            if ($request->has('is_tentative')) {
                $allocation->is_tentative = $request->getIsTentative();
            }
            if ($request->has('note')) {
                $allocation->note = $request->getNote();
            }
            $allocation->save();
            if ($request->has('total_seconds')) {
                $allocationService->setTotal($allocation, $request->getTotalSeconds());
            }
        });

        return $this->lineResource($organization, $allocation, $allocationService);
    }

    /**
     * Delete plan line
     *
     * Removes the line and its planned time. The person stays a member of the project.
     *
     * @throws AuthorizationException
     *
     * @operationId deleteAllocation
     */
    public function destroy(Organization $organization, ProjectAllocation $allocation, AllocationService $allocationService): JsonResponse
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        $allocationService->removeLine($allocation);

        return response()->json(null, 204);
    }

    /**
     * Shift plan line
     *
     * Moves all planned time of the line by a number of weeks (negative: earlier). The total does not change.
     *
     * @throws AuthorizationException
     *
     * @operationId shiftAllocation
     */
    public function shift(Organization $organization, ProjectAllocation $allocation, AllocationShiftRequest $request, AllocationService $allocationService): PlanLineResource
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        $allocationService->shift($allocation, $request->getWeeks());

        return $this->lineResource($organization, $allocation, $allocationService);
    }

    /**
     * Stretch plan line
     *
     * Spreads the total of the line evenly over the weeks from starts_on (default: its first planned week,
     * or the project start) to ends_on. The total does not change.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId stretchAllocation
     */
    public function stretch(Organization $organization, ProjectAllocation $allocation, AllocationStretchRequest $request, AllocationService $allocationService): PlanLineResource
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        $endsOn = $request->getEndsOn();
        if ($endsOn === null) {
            throw ValidationException::withMessages(['ends_on' => ['The ends on field is required.']]);
        }
        $allocationService->stretch($allocation, $endsOn, $request->getStartsOn());

        return $this->lineResource($organization, $allocation, $allocationService);
    }

    /**
     * Spread plan line evenly
     *
     * Spreads the total of the line evenly from its first to its last planned week.
     *
     * @throws AuthorizationException
     *
     * @operationId spreadAllocation
     */
    public function spread(Organization $organization, ProjectAllocation $allocation, AllocationService $allocationService): PlanLineResource
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        $allocationService->spread($allocation);

        return $this->lineResource($organization, $allocation, $allocationService);
    }

    /**
     * Split plan line
     *
     * Moves a share (percent) of the planned time of every week to another person or to a new role-only line.
     * If the person already has a line on the project, the time is added to it. The moved time per week is rounded
     * down to whole minutes, so both lines together keep the total. Returns both lines.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId splitAllocation
     */
    public function split(Organization $organization, ProjectAllocation $allocation, AllocationSplitRequest $request, AllocationService $allocationService): PlanLineCollection
    {
        $this->checkPermission($organization, 'resourcing:plan', allocation: $allocation);

        $memberId = $request->getMemberId();
        $member = $memberId !== null ? Member::query()->findOrFail($memberId) : null;
        [$source, $target] = $allocationService->split($allocation, $request->getPercent(), $member, $request->getRoleLabel());

        $project = $allocation->project;

        return $this->lineCollection($organization, $project, $this->loadLines($project, [$source->getKey(), $target->getKey()]), $allocationService);
    }
}
