<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * Figures of a person (or the totals of the people shown) in one month. Durations are seconds, percentages integers.
 */
readonly class UtilizationMonthDto
{
    /**
     * @param  int  $capacitySeconds  Available capacity in the month (U-D3)
     * @param  int|null  $targetSeconds  Capacity × target, null without target
     * @param  int  $plannedBillableSeconds  Firm planned time on billable projects that are not internal
     * @param  int  $plannedInternalSeconds  Firm planned time on internal projects
     * @param  int  $plannedTentativeSeconds  Tentative planned time on any project
     * @param  int  $actualBillableSeconds  Tracked billable time that is not internal
     * @param  int  $actualNonBillableSeconds  Tracked non-billable time that is not internal
     * @param  int  $actualInternalSeconds  Tracked time on internal projects or tasks, or without a project
     * @param  int|null  $utilization  Actual billable ÷ capacity in percent, null if the capacity is 0 or the month is in the future
     * @param  int|null  $plannedUtilization  Planned billable ÷ capacity in percent, null if the capacity is 0
     * @param  int|null  $variance  Utilization − target (planned utilization − target in future months), null without target
     * @param  int|null  $contractCapUsedSeconds  Used part of the contract cap, null without a cap
     * @param  list<string>  $flags  under_target, over_capacity, off_plan, bench, cap_near, cap_over
     * @param  UtilizationMoneyDto|null  $money  Null if money was not requested
     * @param  int  $capacityToDateSeconds  A8: capacity of the days up to and including today: the capacity in past months, 0 in future months
     * @param  int|null  $utilizationToDate  A8: actual billable ÷ capacity to date in percent: the utilization in past months, null in future months or without capacity to date
     * @param  int|null  $varianceToDate  A8: utilization to date − target, null without target or utilization to date
     */
    public function __construct(
        public int $capacitySeconds,
        public ?int $targetSeconds,
        public int $plannedBillableSeconds,
        public int $plannedInternalSeconds,
        public int $plannedTentativeSeconds,
        public int $actualBillableSeconds,
        public int $actualNonBillableSeconds,
        public int $actualInternalSeconds,
        public ?int $utilization,
        public ?int $plannedUtilization,
        public ?int $variance,
        public ?int $contractCapUsedSeconds,
        public array $flags,
        public ?UtilizationMoneyDto $money,
        public int $capacityToDateSeconds,
        public ?int $utilizationToDate,
        public ?int $varianceToDate,
    ) {}
}
