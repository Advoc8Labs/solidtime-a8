<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Enums\PlanTrackingCompare;

/**
 * A8: filters of the plan vs actual report.
 */
readonly class PlanVsActualFiltersDto
{
    /**
     * @param  string|null  $from  First day of the window (Y-m-d), its whole week counts; null: from the first week
     * @param  string|null  $to  Last day of the window (Y-m-d), its whole week counts; null: today
     * @param  list<string>|null  $clientIds  Only projects of these clients
     * @param  list<string>|null  $projectIds  Only these projects
     * @param  bool  $includeArchived  Include archived projects
     * @param  bool  $includeWithoutPlan  Include projects without plan lines or plan versions
     */
    public function __construct(
        public PlanTrackingCompare $compare = PlanTrackingCompare::Latest,
        public ?string $from = null,
        public ?string $to = null,
        public ?array $clientIds = null,
        public ?array $projectIds = null,
        public bool $includeArchived = false,
        public bool $includeWithoutPlan = false,
    ) {}
}
