<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * A person in the weekly utilization digest: last week's billable time against capacity and target.
 */
readonly class UtilizationDigestPersonDto
{
    /**
     * @param  int|null  $target  Billable utilization target in percent, null without target
     * @param  int  $capacitySeconds  Available capacity last week
     * @param  int  $billableSeconds  Tracked billable time last week (not internal)
     * @param  int|null  $utilization  Billable ÷ capacity in percent, null if the capacity is 0
     * @param  int|null  $variance  Utilization − target in points, null without target or utilization
     */
    public function __construct(
        public string $memberId,
        public string $name,
        public ?string $jobTitle,
        public ?string $department,
        public ?int $target,
        public int $capacitySeconds,
        public int $billableSeconds,
        public ?int $utilization,
        public ?int $variance,
        public bool $isUnderTarget,
    ) {}
}
