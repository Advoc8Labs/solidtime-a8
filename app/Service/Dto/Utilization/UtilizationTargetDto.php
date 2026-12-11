<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * Billable utilization target of a member and where it comes from (U-D4).
 */
readonly class UtilizationTargetDto
{
    public const string SOURCE_MEMBER = 'member';

    /**
     * @param  int|null  $target  Percent of available capacity, null without a target
     * @param  string|null  $source  member, job_title, department or employment_type; null without a target
     */
    public function __construct(
        public ?int $target,
        public ?string $source,
    ) {}
}
