<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Enums\PlanTrackingCompare;
use App\Service\Resourcing\PlanVsActualService;

/**
 * A8: plan vs actual per project, per client and in total. Durations are seconds, money is cents.
 *
 * @phpstan-import-type ProjectRow from PlanVsActualService
 * @phpstan-import-type ClientRow from PlanVsActualService
 * @phpstan-import-type Figures from PlanVsActualService
 */
readonly class PlanVsActualReportDto
{
    /**
     * @param  string|null  $from  Monday of the first week of the window, null: no lower limit
     * @param  string  $to  Monday of the last week of the window
     * @param  string  $currentWeek  Monday of the current week
     * @param  int  $threshold  Tolerance in percent, outside ±threshold is flagged
     * @param  list<ProjectRow>  $projects
     * @param  list<ClientRow>  $clients
     * @param  Figures  $totals
     */
    public function __construct(
        public ?string $from,
        public string $to,
        public string $currentWeek,
        public int $threshold,
        public PlanTrackingCompare $compare,
        public array $projects,
        public array $clients,
        public array $totals,
    ) {}
}
