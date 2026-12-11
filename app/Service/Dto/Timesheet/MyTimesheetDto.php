<?php

declare(strict_types=1);

namespace App\Service\Dto\Timesheet;

use App\Models\TimesheetDay;
use Illuminate\Database\Eloquent\Collection;

/**
 * Timesheet days of the current member in a range, and who approves them
 */
readonly class MyTimesheetDto
{
    /**
     * @param  Collection<int, TimesheetDay>  $days  Submitted, approved and returned days in the range. Days without a row are drafts.
     */
    public function __construct(
        public ?string $approverMemberId,
        public ?string $approverName,
        public Collection $days,
    ) {}
}
