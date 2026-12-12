<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\PlanVsActualRequest;
use App\Http\Resources\V1\Resourcing\PlanVsActualResource;
use App\Models\Organization;
use App\Service\Resourcing\PlanVsActualService;
use App\Service\TimezoneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

/**
 * A8: plan vs actual report over all projects.
 */
class PlanVsActualController extends ResourcingController
{
    /**
     * Plan vs actual report
     *
     * Planned time of each project's approved plan (latest version by default) against tracked time, with the variance
     * in percent and a flag for projects outside ±plan_variance_threshold % of the organization (10 by default) or with
     * time but no plan. Rolled up by client and in total. Needs the plan-vs-actual:view permission. Money (billable
     * amounts and costs in cents) is only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getPlanVsActualReport
     */
    public function index(
        Organization $organization,
        PlanVsActualRequest $request,
        PlanVsActualService $service,
        TimezoneService $timezoneService,
    ): PlanVsActualResource {
        $this->checkPermission($organization, 'plan-vs-actual:view');

        $showCosts = $this->canSeeCosts($organization);
        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));

        $report = $service->report($organization, $request->getFilters(), $today, $showCosts);

        return new PlanVsActualResource($report, $showCosts);
    }
}
