<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * The utilization report: people × months, and the totals per month over the people shown.
 */
readonly class UtilizationReportDto
{
    /**
     * @param  list<string>  $months  Months of the report (Y-m), sorted
     * @param  string  $currentMonth  Month of today (Y-m)
     * @param  list<UtilizationPersonDto>  $people  Sorted by department (nulls last), then name
     * @param  array<string, UtilizationMonthDto>  $totals  Keyed by month (Y-m), without flags
     */
    public function __construct(
        public array $months,
        public string $currentMonth,
        public array $people,
        public array $totals,
    ) {}
}
