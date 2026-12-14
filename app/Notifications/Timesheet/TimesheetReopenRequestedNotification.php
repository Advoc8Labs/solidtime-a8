<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To the approver (or the organization owner when the member has no approver): the member asks to reopen approved days.
 */
class TimesheetReopenRequestedNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        string $organizationId,
        public readonly string $memberName,
        public readonly array $dates,
        public readonly ?string $message = null,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_reopen_requested';
    }

    public function title(): string
    {
        return $this->memberName.' asks you to reopen '.TimesheetText::dayCount(count($this->dates)).' of their approved timesheet';
    }

    public function body(): string
    {
        $dates = TimesheetText::dates($this->dates);
        if ($this->message !== null && $this->message !== '') {
            return $dates.': "'.$this->message.'"';
        }

        return $dates;
    }

    /**
     * The Approved tab lists only recent weeks by default; `from` makes it reach back to the
     * earliest requested day, so the approver can find and reopen it.
     */
    public function path(): string
    {
        $from = $this->dates === [] ? null : min($this->dates);

        return '/approvals?tab=approved'.($from !== null ? '&from='.$from : '');
    }

    public function sendsMail(): bool
    {
        return true;
    }

    protected function actionText(): string
    {
        return 'Review timesheet';
    }
}
