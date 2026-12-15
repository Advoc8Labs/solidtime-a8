<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Events\MemberMadeToPlaceholder;
use App\Exceptions\Api\CanNotRemoveOwnerFromOrganization;
use App\Exceptions\Api\ChangingRoleOfPlaceholderIsNotAllowed;
use App\Exceptions\Api\ChangingRoleToPlaceholderIsNotAllowed;
use App\Exceptions\Api\EntityStillInUseApiException;
use App\Exceptions\Api\InvitationForTheEmailAlreadyExistsApiException;
use App\Exceptions\Api\OnlyOwnerCanChangeOwnership;
use App\Exceptions\Api\OnlyPlaceholdersCanBeMergedIntoAnotherMember;
use App\Exceptions\Api\OrganizationNeedsAtLeastOneOwner;
use App\Exceptions\Api\ThisPlaceholderCanNotBeInvitedUseTheMergeToolInsteadException;
use App\Exceptions\Api\UserIsAlreadyMemberOfOrganizationApiException;
use App\Exceptions\Api\UserNotPlaceholderApiException;
use App\Http\Requests\V1\Member\MemberBulkUpdateRequest;
use App\Http\Requests\V1\Member\MemberDestroyRequest;
use App\Http\Requests\V1\Member\MemberIndexRequest;
use App\Http\Requests\V1\Member\MemberMergeIntoRequest;
use App\Http\Requests\V1\Member\MemberUpdateRequest;
use App\Http\Resources\V1\Member\MemberCollection;
use App\Http\Resources\V1\Member\MemberResource;
use App\Models\Member;
use App\Models\Organization;
use App\Service\BillableRateService;
use App\Service\InvitationService;
use App\Service\MemberService;
use App\Service\MemberSettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MemberController extends Controller
{
    protected function checkPermission(Organization $organization, string $permission, ?Member $member = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($member !== null && $member->organization_id !== $organization->id) {
            throw new AuthorizationException('Member does not belong to organization');
        }
    }

    /**
     * List all members of an organization
     *
     * @throws AuthorizationException
     *
     * @operationId getMembers
     */
    public function index(Organization $organization, MemberIndexRequest $request): MemberCollection
    {
        $this->checkPermission($organization, 'members:view');

        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with(['user'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id')
            ->paginate(config('app.pagination_per_page_default'));

        return new MemberCollection($members, $this->hasPermission($organization, 'resourcing:view-costs'));
    }

    /**
     * Update a member of the organization
     *
     * Setting the cost rate requires the resourcing:view-costs permission, the request is rejected otherwise.
     * The cost rate is only part of the response with that permission.
     *
     * A8: a changed billable rate applies to new time entries. Existing billable time entries that use the rate keep their
     * billable rate unless update_existing_time_entries is true.
     *
     * @throws AuthorizationException
     * @throws OrganizationNeedsAtLeastOneOwner
     * @throws OnlyOwnerCanChangeOwnership
     * @throws ChangingRoleToPlaceholderIsNotAllowed
     * @throws ChangingRoleOfPlaceholderIsNotAllowed
     *
     * @operationId updateMember
     */
    public function update(Organization $organization, Member $member, MemberUpdateRequest $request, BillableRateService $billableRateService, MemberService $memberService): JsonResource
    {
        $this->checkPermission($organization, 'members:update', $member);
        $canViewCosts = $this->hasPermission($organization, 'resourcing:view-costs');
        if ($request->has('cost_rate') && ! $canViewCosts) {
            throw new AuthorizationException('You do not have permission to set the cost rate.');
        }

        $oldBillableRate = $member->billable_rate;
        if ($request->has('billable_rate') && $this->canUseBillableRates($organization)) {
            $member->billable_rate = $request->getBillableRate();
        }
        if ($request->has('role') && $member->role !== $request->getRole()->value) {
            $newRole = $request->getRole();
            $allowOwnerChange = $this->hasPermission($organization, 'members:change-ownership');
            $memberService->changeRole($member, $organization, $newRole, $allowOwnerChange);
        }
        $this->fillResourcingFields($member, $request);
        $member->save();

        // A8: a changed rate applies to new time entries; existing ones are re-priced only on request
        if ($oldBillableRate !== $member->billable_rate && $request->getUpdateExistingTimeEntries()) {
            $billableRateService->updateTimeEntriesBillableRateForMember($member);
        }

        return new MemberResource($member, $canViewCosts);
    }

    /**
     * Update many members
     *
     * A8: sets employment_type, department, weekly_capacity, utilization_target, billable_rate, cost_rate and
     * timesheet_approver_member_id of up to 500 members at once. Each item names a member and only the fields to change; all
     * items are saved or none. Needs members:bulk-update; setting a cost rate also needs resourcing:view-costs.
     * A billable rate is ignored if the organization cannot use billable rates; a changed billable rate applies to new time
     * entries, and also to the member's existing time entries if update_existing_time_entries is true. Returns the updated members.
     *
     * @throws AuthorizationException
     *
     * @operationId updateMultipleMembers
     */
    public function updateMultiple(Organization $organization, MemberBulkUpdateRequest $request, MemberSettingsService $settingsService): MemberCollection
    {
        $this->checkPermission($organization, 'members:bulk-update');
        $canViewCosts = $this->hasPermission($organization, 'resourcing:view-costs');
        if ($request->hasCostRate() && ! $canViewCosts) {
            throw new AuthorizationException('You do not have permission to set the cost rate.');
        }

        $changes = $request->getChanges($this->canUseBillableRates($organization));
        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_keys($changes))
            ->with(['user'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id')
            ->get();

        $settingsService->applyMany($members, $changes, $request->getUpdateExistingTimeEntries());

        return new MemberCollection($members, $canViewCosts);
    }

    /**
     * Sets the resourcing fields (capacity, type, availability, cost rate) that are part of the request.
     * The permission to set the cost rate is checked before.
     */
    private function fillResourcingFields(Member $member, MemberUpdateRequest $request): void
    {
        if ($request->has('employment_type')) {
            $member->employment_type = $request->getEmploymentType();
        }
        if ($request->has('job_title')) {
            $member->job_title = $request->getJobTitle();
        }
        if ($request->has('department')) {
            $member->department = $request->getDepartment();
        }
        if ($request->has('weekly_capacity')) {
            $member->weekly_capacity = $request->getWeeklyCapacity();
        }
        if ($request->has('working_days')) {
            $member->working_days = $request->getWorkingDays();
        }
        if ($request->has('cost_rate')) {
            $member->cost_rate = $request->getCostRate();
        }
        if ($request->has('available_from')) {
            $member->available_from = $request->getAvailableFrom();
        }
        if ($request->has('available_until')) {
            $member->available_until = $request->getAvailableUntil();
        }
        // Fork: timesheet approval
        if ($request->has('timesheet_approver_member_id')) {
            $member->timesheet_approver_member_id = $request->getTimesheetApproverMemberId();
        }
        $this->fillUtilizationFields($member, $request);
    }

    /**
     * Sets the utilization target and the contract cap if they are part of the request.
     * Removing the contract cap also removes its period, the request validation makes sure a cap has a period.
     */
    private function fillUtilizationFields(Member $member, MemberUpdateRequest $request): void
    {
        if ($request->has('utilization_target')) {
            $member->utilization_target = $request->getUtilizationTarget();
        }
        if ($request->has('contract_cap_seconds')) {
            $member->contract_cap_seconds = $request->getContractCapSeconds();
        }
        if ($request->has('contract_cap_period')) {
            $member->contract_cap_period = $request->getContractCapPeriod();
        }
        if ($member->contract_cap_seconds === null) {
            $member->contract_cap_period = null;
        }
    }

    /**
     * Remove a member of the organization.
     *
     * @throws AuthorizationException|EntityStillInUseApiException|CanNotRemoveOwnerFromOrganization
     *
     * @operationId removeMember
     */
    public function destroy(MemberDestroyRequest $request, Organization $organization, Member $member, MemberService $memberService): JsonResponse
    {
        $this->checkPermission($organization, 'members:delete', $member);

        $deleteRelated = $request->getDeleteRelated();

        $memberService->removeMember($member, $organization, $deleteRelated);

        return response()
            ->json(null, 204);
    }

    /**
     * Make a member a placeholder member
     *
     * @throws AuthorizationException|CanNotRemoveOwnerFromOrganization|ChangingRoleOfPlaceholderIsNotAllowed
     *
     * @operationId makePlaceholder
     */
    public function makePlaceholder(Organization $organization, Member $member, MemberService $memberService): JsonResponse
    {
        $this->checkPermission($organization, 'members:make-placeholder', $member);

        if ($member->role === Role::Owner->value) {
            throw new CanNotRemoveOwnerFromOrganization;
        }
        if ($member->role === Role::Placeholder->value) {
            throw new ChangingRoleOfPlaceholderIsNotAllowed;
        }

        $memberService->makeMemberToPlaceholder($member);

        MemberMadeToPlaceholder::dispatch($member, $organization);

        return response()->json(null, 204);
    }

    /**
     * Merge one member into another
     *
     * Only placeholder members (for example people created by an import) can be merged. All time entries and other data of the placeholder
     * are reassigned to the member given in `member_id`, and the placeholder is removed. Find both member IDs with `GET /organizations/{organization}/members`.
     *
     * @throws AuthorizationException
     * @throws OnlyPlaceholdersCanBeMergedIntoAnotherMember
     * @throws Throwable
     *
     * @operationId mergeMember
     */
    public function mergeInto(Organization $organization, Member $member, MemberMergeIntoRequest $request, MemberService $memberService): JsonResponse
    {
        $this->checkPermission($organization, 'members:merge-into', $member);

        $user = $member->user;
        if ($member->role !== Role::Placeholder->value || ! $user->is_placeholder) {
            throw new OnlyPlaceholdersCanBeMergedIntoAnotherMember;
        }
        $memberTo = Member::findOrFail($request->getMemberId());

        DB::transaction(function () use ($organization, $member, $user, $memberTo, $memberService): void {
            $memberService->assignOrganizationEntitiesToDifferentMember($organization, $member, $memberTo);
            $member->delete();
            $user->delete();
        });

        return response()->json(null, 204);
    }

    /**
     * Invite a placeholder member to become a real member of the organization
     *
     * @throws AuthorizationException
     * @throws UserNotPlaceholderApiException
     * @throws UserIsAlreadyMemberOfOrganizationApiException
     * @throws ThisPlaceholderCanNotBeInvitedUseTheMergeToolInsteadException
     * @throws InvitationForTheEmailAlreadyExistsApiException
     *
     * @operationId invitePlaceholder
     */
    public function invitePlaceholder(Organization $organization, Member $member, InvitationService $invitationService): JsonResponse
    {
        $this->checkPermission($organization, 'members:invite-placeholder', $member);
        $user = $member->user;

        if (! $user->is_placeholder) {
            throw new UserNotPlaceholderApiException;
        }

        if (Str::endsWith($user->email, '@solidtime-import.test')) {
            throw new ThisPlaceholderCanNotBeInvitedUseTheMergeToolInsteadException;
        }

        $invitationService->inviteUser($organization, $user->email, Role::Employee, $this->user());

        return response()->json(null, 204);
    }
}
