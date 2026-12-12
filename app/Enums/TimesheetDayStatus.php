<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Status of a day in a member's timesheet. A day without a row is a draft: the member can still edit it.
 */
enum TimesheetDayStatus: string
{
    use LaravelEnumHelper;

    /**
     * Sent to the approver. Locked: nobody can change its time entries.
     */
    case Submitted = 'submitted';

    /**
     * Accepted by the approver. Locked: nobody can change its time entries.
     */
    case Approved = 'approved';

    /**
     * Sent back to the member with a comment, or reopened after approval. The member can edit it and submit it again.
     */
    case Returned = 'returned';

    public function isLocked(): bool
    {
        return $this !== self::Returned;
    }
}
