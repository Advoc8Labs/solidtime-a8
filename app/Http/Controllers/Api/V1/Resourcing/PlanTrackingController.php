<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\PlanTrackingRequest;
use App\Http\Resources\V1\Resourcing\PlanTrackingResource;
use App\Models\Organization;
use App\Models\Project;
use App\Service\Resourcing\PlanTrackingService;
use App\Service\TimezoneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

class PlanTrackingController extends ResourcingController
{
    /**
     * Get project plan tracking
     *
     * Planned against actual time of the project: KPIs, the status sentence, the "Needs attention" list with a
     * suggested fix per item, the weekly series and a row per person. Compares with the latest plan version,
     * the baseline or the live plan (a missing version falls back to the live plan).
     * Money fields are only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getProjectPlanTracking
     */
    public function show(
        Organization $organization,
        Project $project,
        PlanTrackingRequest $request,
        PlanTrackingService $trackingService,
        TimezoneService $timezoneService,
    ): PlanTrackingResource {
        $this->checkPermission($organization, 'resourcing:view:all', $project);

        $showCosts = $this->canSeeCosts($organization);
        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));
        $project->setRelation('organization', $organization);

        $tracking = $trackingService->track($project, $request->getCompare(), $today, $showCosts);

        return new PlanTrackingResource($project, $tracking, $showCosts);
    }
}
