<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * Capacity of one member in one ISO week.
 */
readonly class WeekCapacityDto
{
    /**
     * @param  int  $seconds  Available seconds in the week
     * @param  int  $workingDays  Working days of the member in the week, before leave, holidays and the availability window
     * @param  int  $availableDays  Working days that are left after leave, holidays and the availability window
     * @param  int  $leaveDays  Working days covered by a leave of the member
     * @param  int  $holidayDays  Working days that are organization holidays (FTE members only, leave days not included)
     */
    public function __construct(
        public int $seconds,
        public int $workingDays,
        public int $availableDays,
        public int $leaveDays,
        public int $holidayDays,
    ) {}
}
