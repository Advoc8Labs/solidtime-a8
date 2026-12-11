<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * Content of the weekly utilization digest of one organization (U-D11).
 */
readonly class UtilizationDigestDto
{
    /**
     * @param  string  $weekStart  Monday of last week (Y-m-d)
     * @param  string  $weekEnd  Sunday of last week (Y-m-d)
     * @param  string  $benchStart  Monday of the first of the next weeks (Y-m-d)
     * @param  string  $benchEnd  Sunday of the last of the next weeks (Y-m-d)
     * @param  string  $month  Current month (Y-m), used for the contract caps
     * @param  int  $teamCapacitySeconds  Capacity of everyone last week
     * @param  int  $teamBillableSeconds  Tracked billable time of everyone last week
     * @param  int|null  $teamUtilization  Σ billable ÷ Σ capacity in percent, null if the capacity is 0
     * @param  int|null  $teamTarget  Blended target: Σ (capacity × target) ÷ Σ capacity of the people with a target
     * @param  list<UtilizationDigestPersonDto>  $people  Everyone with capacity or billable time last week
     * @param  list<UtilizationDigestPersonDto>  $underTarget  People more than the threshold under their target last week
     * @param  list<UtilizationDigestBenchDto>  $bench  People whose firm planned utilization in the next weeks is under target
     * @param  list<UtilizationDigestCapDto>  $caps  People near or over their contract cap
     */
    public function __construct(
        public string $organizationName,
        public string $weekStart,
        public string $weekEnd,
        public string $benchStart,
        public string $benchEnd,
        public string $month,
        public int $teamCapacitySeconds,
        public int $teamBillableSeconds,
        public ?int $teamUtilization,
        public ?int $teamTarget,
        public array $people,
        public array $underTarget,
        public array $bench,
        public array $caps,
    ) {}

    /**
     * Nothing worth sending: nobody had capacity or billable time, and nobody is on the bench or near a cap.
     */
    public function isEmpty(): bool
    {
        return count($this->people) === 0 && count($this->bench) === 0 && count($this->caps) === 0;
    }
}
