<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To the approver: the member took submitted days back before they were reviewed. In the app only, no email.
 */
class TimesheetWithdrawnNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates
     */
    public function __construct(
        string $organizationId,
        public readonly string $memberName,
        public readonly array $dates,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_withdrawn';
    }

    public function title(): string
    {
        return $this->memberName.' withdrew '.TimesheetText::dayCount(count($this->dates)).' from approval';
    }

    public function body(): string
    {
        return TimesheetText::dates($this->dates);
    }

    public function path(): string
    {
        return '/approvals';
    }

    public function sendsMail(): bool
    {
        return false;
    }
}
