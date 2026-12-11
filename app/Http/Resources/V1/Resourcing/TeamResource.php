<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Service\Resourcing\TeamService;
use Illuminate\Http\Request;

/**
 * The Team view: people × weeks, sorted most free first, with the visible weeks and the unassigned roles.
 *
 * @phpstan-import-type TeamPerson from TeamService
 * @phpstan-import-type TeamUnassignedRole from TeamService
 *
 * @property list<TeamPerson> $resource
 */
class TeamResource extends BaseResource
{
    /**
     * @param  list<TeamPerson>  $people
     * @param  list<string>  $weekKeys
     * @param  list<TeamUnassignedRole>  $unassignedRoles
     */
    public function __construct(
        array $people,
        private readonly array $weekKeys,
        private readonly array $unassignedRoles,
    ) {
        parent::__construct($people);
    }

    /**
     * Transform the resource into an array.
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(Request $request): array
    {
        $people = [];
        foreach ($this->resource as $person) {
            $people[] = [
                'member_id' => $person['member_id'],
                'name' => $person['name'],
                'job_title' => $person['job_title'],
                'department' => $person['department'],
                'employment_type' => $person['employment_type'],
                'is_placeholder' => $person['is_placeholder'],
                /** Whether the person passes the search (role, free hours in every visible week). Always true without a search. */
                'matches' => $person['matches'],
                /** Free seconds (capacity minus firm load, at least 0 per week) summed over the visible weeks */
                'free_total_seconds' => $person['free_total_seconds'],
                /** Keyed by the monday of the week (Y-m-d) */
                'weeks' => $person['weeks'],
            ];
        }

        return $people;
    }

    /**
     * Data next to "data" in the response.
     *
     * @return array{weeks: list<string>, unassigned_roles: list<TeamUnassignedRole>}
     */
    public function with(Request $request): array
    {
        return [
            /** Visible weeks (mondays, Y-m-d) */
            'weeks' => $this->weekKeys,
            /** Role-only lines with planned time in the visible weeks */
            'unassigned_roles' => $this->unassignedRoles,
        ];
    }
}
