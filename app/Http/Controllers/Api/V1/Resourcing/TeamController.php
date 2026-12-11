<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\TeamIndexRequest;
use App\Http\Resources\V1\Resourcing\TeamResource;
use App\Models\Organization;
use App\Service\Dto\Resourcing\TeamFiltersDto;
use App\Service\Dto\Resourcing\TeamViewDto;
use App\Service\Resourcing\TeamService;
use App\Service\Resourcing\WeekService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

class TeamController extends ResourcingController
{
    /**
     * Get resourcing team
     *
     * People × weeks: capacity, firm and tentative planned load, unplanned tracked load, leave and holidays, and the
     * projects behind each week; sorted most free first. Filters (mine, department, type, include_placeholders) remove
     * people from the list. Search criteria (role, min_free_seconds, over the requested weeks) only set "matches",
     * non-matching people are still returned. Also returns the role-only lines with planned time in the weeks.
     *
     * @throws AuthorizationException
     *
     * @operationId getResourcingTeam
     */
    public function index(Organization $organization, TeamIndexRequest $request, TeamService $teamService, WeekService $weekService): TeamResource
    {
        $this->checkPermission($organization, 'resourcing:view:all');

        $weekKeys = $this->weeks($request, $weekService);
        $viewer = $this->member($organization);
        $filters = new TeamFiltersDto(
            mine: $request->getMine(),
            department: $request->getDepartment(),
            type: $request->getType(),
            includePlaceholders: $request->getIncludePlaceholders(),
            role: $request->getRole(),
            minFreeSeconds: $request->getMinFreeSeconds(),
        );

        return new TeamResource(new TeamViewDto(
            people: $teamService->people($organization, $viewer, $weekKeys, $filters),
            weekKeys: $weekKeys,
            unassignedRoles: $teamService->unassignedRoles($organization, $viewer, $weekKeys, $filters),
        ));
    }

    /**
     * Weeks of the view: from the requested range, by default the current week and the 9 weeks after it.
     *
     * @return non-empty-list<string>
     */
    private function weeks(TeamIndexRequest $request, WeekService $weekService): array
    {
        $from = $request->getFrom();
        $to = $request->getTo();
        if ($from === null) {
            $from = $to !== null
                ? $to->copy()->subWeeks(TeamIndexRequest::DEFAULT_WEEKS - 1)
                : Carbon::now('UTC')->startOfDay();
        }
        if ($to === null || $to->lt($from)) {
            $to = $from->copy()->addWeeks(TeamIndexRequest::DEFAULT_WEEKS - 1);
        }
        $weekKeys = array_slice($weekService->weekKeysBetween($from, $to), 0, TeamIndexRequest::MAX_WEEKS);
        if (count($weekKeys) === 0) {
            // weekKeysBetween always returns at least the week of $from
            throw new \LogicException('No weeks');
        }

        return $weekKeys;
    }
}
