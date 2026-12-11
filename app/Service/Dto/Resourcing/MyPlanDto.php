<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * The plan of one member for one week ("My plan" dashboard card and timer project picker).
 */
readonly class MyPlanDto
{
    /**
     * @param  string  $weekStart  Monday of the week (Y-m-d)
     * @param  int  $capacitySeconds  Capacity of the member in the week
     * @param  list<MyPlanLineDto>  $lines  Lines with planned time in the week, most time left first
     * @param  int  $unplannedLoggedSeconds  Tracked seconds in the week that are not on the project of one of the lines
     * @param  list<MyPlanWeekDto>  $comingUp  The weeks after the week
     */
    public function __construct(
        public string $weekStart,
        public int $capacitySeconds,
        public array $lines,
        public int $unplannedLoggedSeconds,
        public array $comingUp,
    ) {}
}
