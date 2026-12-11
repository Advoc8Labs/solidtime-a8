<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Enums\EmploymentType;

/**
 * Filters and search criteria of the Team view. Filters exclude people, search criteria only mark them as matching.
 */
readonly class TeamFiltersDto
{
    /**
     * @param  bool  $mine  Filter: only people who share a project plan with the viewer, and the viewer
     * @param  string|null  $department  Filter: department, case-insensitive and exact
     * @param  EmploymentType|null  $type  Filter: employment type
     * @param  bool  $includePlaceholders  Filter: include placeholder members
     * @param  string|null  $role  Search: case-insensitive part of the job title or of a role label of a plan line of the person
     * @param  int|null  $minFreeSeconds  Search: free seconds (capacity minus firm load) needed in every week
     */
    public function __construct(
        public bool $mine = false,
        public ?string $department = null,
        public ?EmploymentType $type = null,
        public bool $includePlaceholders = false,
        public ?string $role = null,
        public ?int $minFreeSeconds = null,
    ) {}

    public function hasSearch(): bool
    {
        return $this->role !== null || $this->minFreeSeconds !== null;
    }
}
