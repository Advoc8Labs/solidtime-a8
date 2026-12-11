<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Service\Resourcing\TeamService;

/**
 * The Team view: people × weeks, the visible weeks and the unassigned roles.
 *
 * @phpstan-import-type TeamPerson from TeamService
 * @phpstan-import-type TeamUnassignedRole from TeamService
 */
readonly class TeamViewDto
{
    /**
     * @param  list<TeamPerson>  $people  Sorted most free first
     * @param  list<string>  $weekKeys  Visible weeks (mondays, Y-m-d)
     * @param  list<TeamUnassignedRole>  $unassignedRoles  Role-only lines with planned time in the visible weeks
     */
    public function __construct(
        public array $people,
        public array $weekKeys,
        public array $unassignedRoles,
    ) {}
}
