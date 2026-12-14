<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To the member: the approver approved, returned or reopened days. Returned and reopened days are also sent by email,
 * because they need action.
 */
class TimesheetReviewedNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        string $organizationId,
        public readonly string $reviewerName,
        public readonly array $dates,
        public readonly bool $approved,
        public readonly ?string $comment = null,
        public readonly bool $reopened = false,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        if ($this->approved) {
            return 'timesheet_approved';
        }

        return $this->reopened ? 'timesheet_reopened' : 'timesheet_returned';
    }

    public function title(): string
    {
        $action = $this->approved ? 'approved' : ($this->reopened ? 'reopened' : 'returned');

        return $this->reviewerName.' '.$action.' '.TimesheetText::dayCount(count($this->dates)).' of your timesheet';
    }

    public function body(): string
    {
        $dates = TimesheetText::dates($this->dates);
        if ($this->comment !== null && $this->comment !== '') {
            return $dates.': "'.$this->comment.'"';
        }

        return $dates;
    }

    public function path(): string
    {
        $dates = $this->dates;
        sort($dates);

        return '/timesheet?week='.TimesheetText::weekOf($dates[0] ?? now()->toDateString());
    }

    public function sendsMail(): bool
    {
        return ! $this->approved;
    }
}
