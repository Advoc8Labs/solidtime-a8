<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Resources\V1\Resourcing\PlanLineCollection;
use App\Http\Resources\V1\Resourcing\PlanLineResource;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Resourcing\AllocationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;

/**
 * Shared checks and response helpers of the resourcing controllers.
 */
abstract class ResourcingController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    protected function checkPermission(Organization $organization, string $permission, ?Project $project = null, ?ProjectAllocation $allocation = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($project !== null) {
            $this->checkProjectBelongsToOrganization($organization, $project);
        }
        if ($allocation !== null) {
            $this->checkAllocationBelongsToOrganization($organization, $allocation);
        }
    }

    /**
     * @throws AuthorizationException
     */
    protected function checkProjectBelongsToOrganization(Organization $organization, Project $project): void
    {
        if ($project->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Project does not belong to organization');
        }
    }

    /**
     * @throws AuthorizationException
     */
    protected function checkAllocationBelongsToOrganization(Organization $organization, ProjectAllocation $allocation): void
    {
        if ($allocation->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Plan line does not belong to organization');
        }
    }

    /**
     * Whether money fields (rates, billable amounts, costs) are part of the response.
     */
    protected function canSeeCosts(Organization $organization): bool
    {
        return $this->hasPermission($organization, 'resourcing:view-costs');
    }

    /**
     * Lines of the project, sorted like in the plan, with everything the line resource needs.
     *
     * @param  list<string>|null  $allocationIds  Only these lines, all lines if null
     * @return Collection<int, ProjectAllocation>
     */
    protected function loadLines(Project $project, ?array $allocationIds = null, ?string $memberId = null): Collection
    {
        $query = ProjectAllocation::query()
            ->whereBelongsTo($project, 'project')
            ->with(['weeks', 'member.user'])
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id');
        if ($allocationIds !== null) {
            $query->whereIn('id', $allocationIds);
        }
        if ($memberId !== null) {
            $query->where('member_id', '=', $memberId);
        }
        $lines = $query->get();
        foreach ($lines as $line) {
            $line->setRelation('project', $project);
        }

        return $lines;
    }

    /**
     * @param  Collection<int, ProjectAllocation>  $lines
     */
    protected function lineCollection(Organization $organization, Project $project, Collection $lines, AllocationService $allocationService): PlanLineCollection
    {
        $showCosts = $this->canSeeCosts($organization);
        $billRates = $showCosts ? $allocationService->billRates($organization, $project, $lines) : [];

        return new PlanLineCollection($lines, $showCosts, $billRates);
    }

    protected function lineResource(Organization $organization, ProjectAllocation $allocation, AllocationService $allocationService): PlanLineResource
    {
        $project = $allocation->project;
        $line = $this->loadLines($project, [$allocation->getKey()])->first();
        if ($line === null) {
            // The line was just written in this request, so it exists
            throw new \LogicException('Plan line not found');
        }
        $showCosts = $this->canSeeCosts($organization);
        $billRate = $showCosts ? ($allocationService->billRates($organization, $project, new Collection([$line]))[$line->getKey()] ?? null) : null;

        return new PlanLineResource($line, $showCosts, $billRate);
    }
}
