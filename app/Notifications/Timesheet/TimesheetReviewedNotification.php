<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To the member: the approver approved or returned days. Only returned days are also sent by email, because they need action.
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
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return $this->approved ? 'timesheet_approved' : 'timesheet_returned';
    }

    public function title(): string
    {
        return $this->reviewerName.' '.($this->approved ? 'approved' : 'returned').' '.TimesheetText::dayCount(count($this->dates)).' of your timesheet';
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
