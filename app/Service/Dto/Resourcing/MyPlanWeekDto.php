<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * Planned time of the current member over all their plan lines in one week, and their capacity.
 */
readonly class MyPlanWeekDto
{
    /**
     * @param  string  $weekStart  Monday of the week (Y-m-d)
     * @param  int  $plannedSeconds  Planned seconds over all lines of the member, tentative ones included
     * @param  int  $capacitySeconds  Capacity of the member in the week
     */
    public function __construct(
        public string $weekStart,
        public int $plannedSeconds,
        public int $capacitySeconds,
    ) {}
}
