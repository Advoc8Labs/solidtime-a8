<?php

declare(strict_types=1);

namespace App\Service\Dto\Timesheet;

/**
 * What the current member needs to know about timesheet approval in the navigation
 */
readonly class TimesheetSummaryDto
{
    public function __construct(
        public ?string $approverName,
        public bool $isApprover,
        public bool $canApproveAll,
        public int $pendingReviewCount,
    ) {}
}
