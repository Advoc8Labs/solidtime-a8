<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To the approver: a member submitted days for approval
 */
class TimesheetSubmittedNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        string $organizationId,
        public readonly string $memberName,
        public readonly array $dates,
        public readonly int $trackedSeconds,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_submitted';
    }

    public function title(): string
    {
        return $this->memberName.' submitted '.TimesheetText::dayCount(count($this->dates)).' for approval';
    }

    public function body(): string
    {
        return TimesheetText::dates($this->dates).' · '.TimesheetText::duration($this->trackedSeconds);
    }

    public function path(): string
    {
        return '/approvals';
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
