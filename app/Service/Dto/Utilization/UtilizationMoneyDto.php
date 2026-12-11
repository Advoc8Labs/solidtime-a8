<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * Money of a person (or the totals) in a month, in cents (U-D9). Parts are null when the rates are missing.
 */
readonly class UtilizationMoneyDto
{
    /**
     * @param  int|null  $revenue  Billable time × the billable rate stored on each time entry
     * @param  int|null  $cost  All tracked time × the cost rate of the member
     * @param  int|null  $margin  Revenue − cost, null if one of them is null
     */
    public function __construct(
        public ?int $revenue,
        public ?int $cost,
        public ?int $margin,
    ) {}
}
