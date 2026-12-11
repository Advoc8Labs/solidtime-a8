<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Resourcing\MemberLeaveStoreRequest;
use App\Http\Requests\V1\Resourcing\MemberLeaveUpdateRequest;
use App\Http\Resources\V1\Resourcing\MemberLeaveCollection;
use App\Http\Resources\V1\Resourcing\MemberLeaveResource;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class MemberLeaveController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    private function checkMemberBelongsToOrganization(Organization $organization, Member $member): void
    {
        if ($member->organization_id !== $organization->id) {
            throw new AuthorizationException('Member does not belong to organization');
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function checkLeaveBelongsToOrganization(Organization $organization, MemberLeave $leave): void
    {
        if ($leave->organization_id !== $organization->id) {
            throw new AuthorizationException('Leave does not belong to organization');
        }
    }

    /**
     * The leaves of a member can be managed by the member themself or by anyone with the members:update permission.
     *
     * @throws AuthorizationException
     */
    private function checkCanManageLeavesOf(Organization $organization, string $memberId): void
    {
        if ($this->hasPermission($organization, 'members:update')) {
            return;
        }
        if ($this->member($organization)->getKey() === $memberId) {
            return;
        }
        throw new AuthorizationException;
    }

    /**
     * Get the leaves of a member
     *
     * Returns all leaves of the member, the latest first. Allowed for the member themself or with the members:update permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getMemberLeaves
     */
    public function index(Organization $organization, Member $member): MemberLeaveCollection
    {
        $this->checkMemberBelongsToOrganization($organization, $member);
        $this->checkCanManageLeavesOf($organization, $member->getKey());

        $leaves = MemberLeave::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereBelongsTo($member, 'member')
            ->orderBy('starts_on', 'desc')
            ->orderBy('id')
            ->get();

        return new MemberLeaveCollection($leaves);
    }

    /**
     * Create a leave for a member
     *
     * Allowed for the member themself or with the members:update permission.
     *
     * @throws AuthorizationException
     *
     * @operationId createMemberLeave
     */
    public function store(Organization $organization, Member $member, MemberLeaveStoreRequest $request): JsonResponse
    {
        $this->checkMemberBelongsToOrganization($organization, $member);
        $this->checkCanManageLeavesOf($organization, $member->getKey());

        $leave = new MemberLeave;
        $leave->organization()->associate($organization);
        $leave->member()->associate($member);
        $leave->starts_on = $request->getStartsOn();
        $leave->ends_on = $request->getEndsOn();
        $leave->kind = $request->getKind();
        $leave->note = $request->getNote();
        $leave->save();

        return (new MemberLeaveResource($leave))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update a leave
     *
     * Allowed for the member the leave is for or with the members:update permission.
     *
     * @throws AuthorizationException
     *
     * @operationId updateMemberLeave
     */
    public function update(Organization $organization, MemberLeave $leave, MemberLeaveUpdateRequest $request): MemberLeaveResource
    {
        $this->checkLeaveBelongsToOrganization($organization, $leave);
        $this->checkCanManageLeavesOf($organization, $leave->member_id);

        if ($request->has('starts_on')) {
            $leave->starts_on = $request->getStartsOn();
        }
        if ($request->has('ends_on')) {
            $leave->ends_on = $request->getEndsOn();
        }
        if ($request->has('kind')) {
            $leave->kind = $request->getKind();
        }
        if ($request->has('note')) {
            $leave->note = $request->getNote();
        }
        $leave->save();

        return new MemberLeaveResource($leave);
    }

    /**
     * Delete a leave
     *
     * Allowed for the member the leave is for or with the members:update permission.
     *
     * @throws AuthorizationException
     *
     * @operationId deleteMemberLeave
     */
    public function destroy(Organization $organization, MemberLeave $leave): JsonResponse
    {
        $this->checkLeaveBelongsToOrganization($organization, $leave);
        $this->checkCanManageLeavesOf($organization, $leave->member_id);

        $leave->delete();

        return response()->json(null, 204);
    }
}
