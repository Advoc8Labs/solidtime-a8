<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

use App\Enums\EmploymentType;

/**
 * Filters of the utilization report. Every filter removes people from the report.
 */
readonly class UtilizationFiltersDto
{
    /**
     * @param  string|null  $department  Department, case-insensitive and exact
     * @param  EmploymentType|null  $type  Employment type
     * @param  string|null  $memberId  Only this member
     * @param  bool  $includePlaceholders  Include placeholder members
     */
    public function __construct(
        public ?string $department = null,
        public ?EmploymentType $type = null,
        public ?string $memberId = null,
        public bool $includePlaceholders = true,
    ) {}
}
