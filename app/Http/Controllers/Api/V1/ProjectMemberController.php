<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\InactiveUserCanNotBeUsedApiException;
use App\Exceptions\Api\UserIsAlreadyMemberOfProjectApiException;
use App\Http\Requests\V1\ProjectMember\ProjectMemberDestroyRequest;
use App\Http\Requests\V1\ProjectMember\ProjectMemberIndexRequest;
use App\Http\Requests\V1\ProjectMember\ProjectMemberStoreRequest;
use App\Http\Requests\V1\ProjectMember\ProjectMemberUpdateRequest;
use App\Http\Resources\V1\ProjectMember\ProjectMemberCollection;
use App\Http\Resources\V1\ProjectMember\ProjectMemberResource;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Service\BillableRateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectMemberController extends Controller
{
    protected function checkPermission(Organization $organization, string $permission, ?Project $project = null, ?ProjectMember $projectMember = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($project !== null && $project->organization_id !== $organization->id) {
            throw new AuthorizationException('Project does not belong to organization');
        }
        if ($projectMember !== null && $projectMember->project->organization_id !== $organization->id) {
            throw new AuthorizationException('Project member does not belong to organization');
        }
    }

    /**
     * Get project members for project
     *
     * @throws AuthorizationException
     *
     * @operationId getProjectMembers
     */
    public function index(Organization $organization, Project $project, ProjectMemberIndexRequest $request): ProjectMemberCollection
    {
        $this->checkPermission($organization, 'project-members:view', $project);

        $projectMembers = ProjectMember::query()
            ->whereBelongsTo($project, 'project')
            ->orderBy('created_at', 'desc')
            ->orderBy('id')
            ->paginate(config('app.pagination_per_page_default'));

        return new ProjectMemberCollection($projectMembers);
    }

    /**
     * Add project member to project
     *
     * A8: a project rate applies to the member's new time entries on the project. Their existing billable time entries on the
     * project keep their billable rate unless update_existing_time_entries is true.
     *
     * @throws AuthorizationException|InactiveUserCanNotBeUsedApiException|UserIsAlreadyMemberOfProjectApiException
     *
     * @operationId createProjectMember
     */
    public function store(Organization $organization, Project $project, ProjectMemberStoreRequest $request, BillableRateService $billableRateService): JsonResource
    {
        $this->checkPermission($organization, 'project-members:create', $project);

        $member = Member::findOrFail((string) $request->input('member_id'));
        if ($member->user->is_placeholder) {
            throw new InactiveUserCanNotBeUsedApiException;
        }
        if (ProjectMember::whereBelongsTo($project, 'project')->whereBelongsTo($member, 'member')->exists()) {
            throw new UserIsAlreadyMemberOfProjectApiException;
        }

        $projectMember = new ProjectMember;
        $projectMember->billable_rate = $this->canUseBillableRates($organization) ? $request->getBillableRate() : null;
        $projectMember->member()->associate($member);
        $projectMember->user()->associate($member->user);
        $projectMember->project()->associate($project);
        $projectMember->save();

        // A8: the rate applies to new time entries; existing ones are re-priced only on request
        if ($projectMember->billable_rate !== null && $request->getUpdateExistingTimeEntries()) {
            $billableRateService->updateTimeEntriesBillableRateForProjectMember($projectMember);
        }

        return new ProjectMemberResource($projectMember);
    }

    /**
     * Update project member
     *
     * A8: a changed billable rate applies to new time entries. Existing billable time entries that use the rate keep their
     * billable rate unless update_existing_time_entries is true.
     *
     * @throws AuthorizationException
     *
     * @operationId updateProjectMember
     */
    public function update(Organization $organization, ProjectMember $projectMember, ProjectMemberUpdateRequest $request, BillableRateService $billableRateService): JsonResource
    {
        $this->checkPermission($organization, 'project-members:update', projectMember: $projectMember);
        $oldBillableRate = $projectMember->billable_rate;
        if ($this->canUseBillableRates($organization)) {
            $projectMember->billable_rate = $request->getBillableRate();
        }
        $projectMember->save();

        // A8: a changed rate applies to new time entries; existing ones are re-priced only on request
        if ($oldBillableRate !== $projectMember->billable_rate && $request->getUpdateExistingTimeEntries()) {
            $billableRateService->updateTimeEntriesBillableRateForProjectMember($projectMember);
        }

        return new ProjectMemberResource($projectMember);
    }

    /**
     * Delete project member
     *
     * A8: if the project member had a project rate, their new time entries on the project use the rate that applies now
     * (project, member or organization rate). Existing time entries keep their billable rate unless the query parameter
     * update_existing_time_entries is true.
     *
     * @throws AuthorizationException
     *
     * @operationId deleteProjectMember
     */
    public function destroy(Organization $organization, ProjectMember $projectMember, ProjectMemberDestroyRequest $request, BillableRateService $billableRateService): JsonResponse
    {
        $this->checkPermission($organization, 'project-members:delete', projectMember: $projectMember);

        $hadBillableRate = $projectMember->billable_rate !== null;
        $project = $projectMember->project;
        $member = $projectMember->member;

        $projectMember->delete();

        // A8: like a rate change, the fallback rate applies to new time entries; existing ones are re-priced only on request
        if ($hadBillableRate && $request->getUpdateExistingTimeEntries()) {
            $billableRateService->updateTimeEntriesBillableRateForMember($member);
            $billableRateService->updateTimeEntriesBillableRateForProject($project);
            $billableRateService->updateTimeEntriesBillableRateForOrganization($organization);
        }

        return response()
            ->json(null, 204);
    }
}
