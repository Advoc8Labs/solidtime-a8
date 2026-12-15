<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * A8: to the member: the approver took back an approval they had just made. The days wait for review again.
 * In the app only, like the approval itself.
 */
class TimesheetApprovalUndoneNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        string $organizationId,
        public readonly string $reviewerName,
        public readonly array $dates,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_approval_undone';
    }

    public function title(): string
    {
        return $this->reviewerName.' undid the approval of '.TimesheetText::dayCount(count($this->dates)).' of your timesheet';
    }

    public function body(): string
    {
        return TimesheetText::dates($this->dates).': waiting for review again';
    }

    public function path(): string
    {
        $dates = $this->dates;
        sort($dates);

        return '/timesheet?week='.TimesheetText::weekOf($dates[0] ?? now()->toDateString());
    }

    public function sendsMail(): bool
    {
        return false;
    }
}
