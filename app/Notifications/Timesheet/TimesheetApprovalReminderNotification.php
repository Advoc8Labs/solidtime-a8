<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To an approver: submitted days are waiting for review
 */
class TimesheetApprovalReminderNotification extends TimesheetNotification
{
    public function __construct(
        string $organizationId,
        public readonly int $dayCount,
        public readonly int $memberCount,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_approval_reminder';
    }

    public function title(): string
    {
        return 'Timesheets are waiting for your approval';
    }

    public function body(): string
    {
        return TimesheetText::dayCount($this->dayCount).' from '.$this->memberCount.' '.($this->memberCount === 1 ? 'person' : 'people');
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
        return 'Review timesheets';
    }
}
