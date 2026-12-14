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

    public function path(): string
    {
        return '/approvals?tab=approved';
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
