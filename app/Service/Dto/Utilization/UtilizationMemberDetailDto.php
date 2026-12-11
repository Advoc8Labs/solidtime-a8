<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * One person in one month: the month figures and the per-project breakdown.
 */
readonly class UtilizationMemberDetailDto
{
    /**
     * @param  string  $month  Month (Y-m)
     * @param  string  $currentMonth  Month of today (Y-m)
     * @param  UtilizationPersonDto  $person  Plan accuracy over the completed weeks of the month
     * @param  list<UtilizationProjectDto>  $projects  Sorted by actual + planned time, most first
     * @param  int  $noProjectSeconds  Tracked time without a project (counts as internal)
     */
    public function __construct(
        public string $month,
        public string $currentMonth,
        public UtilizationPersonDto $person,
        public UtilizationMonthDto $figures,
        public array $projects,
        public int $noProjectSeconds,
    ) {}
}
