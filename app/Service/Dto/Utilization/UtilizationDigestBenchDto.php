<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * A person on the bench in the next weeks: firm planned billable time under target.
 */
readonly class UtilizationDigestBenchDto
{
    /**
     * @param  int  $target  Billable utilization target in percent
     * @param  int  $capacitySeconds  Available capacity in the next weeks
     * @param  int  $plannedBillableSeconds  Firm planned billable time in the next weeks
     * @param  int  $plannedUtilization  Planned billable ÷ capacity in percent
     */
    public function __construct(
        public string $memberId,
        public string $name,
        public int $target,
        public int $capacitySeconds,
        public int $plannedBillableSeconds,
        public int $plannedUtilization,
    ) {}
}
