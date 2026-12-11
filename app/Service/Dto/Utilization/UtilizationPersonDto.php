<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * A person of the utilization report with their target, contract cap, plan accuracy and month figures.
 */
readonly class UtilizationPersonDto
{
    /**
     * @param  string  $employmentType  fte, freelance or crew
     * @param  int|null  $target  Billable utilization target in percent
     * @param  string|null  $targetSource  member, job_title, department or employment_type
     * @param  int|null  $contractCapSeconds  Contract cap, null without a cap
     * @param  string|null  $contractCapPeriod  month or contract, null without a cap
     * @param  int|null  $planAccuracy  Plan accuracy in percent over the completed weeks (U-D8), null if nothing was planned
     * @param  array<string, UtilizationMonthDto>  $months  Keyed by month (Y-m)
     */
    public function __construct(
        public string $memberId,
        public string $name,
        public ?string $jobTitle,
        public ?string $department,
        public string $employmentType,
        public bool $isPlaceholder,
        public ?int $target,
        public ?string $targetSource,
        public ?int $contractCapSeconds,
        public ?string $contractCapPeriod,
        public ?int $planAccuracy,
        public array $months,
    ) {}
}
