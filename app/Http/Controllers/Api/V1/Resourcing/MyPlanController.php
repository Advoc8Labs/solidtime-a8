<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\MyPlanShowRequest;
use App\Http\Resources\V1\Resourcing\MyPlanResource;
use App\Models\Organization;
use App\Service\Resourcing\MyPlanService;
use App\Service\Resourcing\WeekService;
use App\Service\TimezoneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

class MyPlanController extends ResourcingController
{
    /**
     * Get my resourcing
     *
     * The plan of the current member for one week: per plan line the planned, tracked and left time on its project,
     * the tracked time on other projects, the capacity, and planned time and capacity of the next 4 weeks.
     * Only ever contains the current member's own lines, and no money fields.
     *
     * @throws AuthorizationException
     *
     * @operationId getMyResourcing
     */
    public function show(
        Organization $organization,
        MyPlanShowRequest $request,
        MyPlanService $myPlanService,
        WeekService $weekService,
        TimezoneService $timezoneService,
    ): MyPlanResource {
        $this->checkPermission($organization, 'resourcing:view:own');
        $member = $this->member($organization);

        $day = $request->getWeek() ?? Carbon::now($timezoneService->getTimezoneFromUser($this->user()));

        return new MyPlanResource($myPlanService->forMember($member, $weekService->weekKey($day)));
    }
}
