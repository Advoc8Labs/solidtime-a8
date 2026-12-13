<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Service\Timesheet\TimesheetText;

/**
 * To a member: days of the week are not submitted yet
 */
class TimesheetSubmitReminderNotification extends TimesheetNotification
{
    /**
     * @param  array<int, string>  $dates  The days that are not submitted yet
     */
    public function __construct(
        string $organizationId,
        public readonly array $dates,
    ) {
        parent::__construct($organizationId);
    }

    public function kind(): string
    {
        return 'timesheet_submit_reminder';
    }

    public function title(): string
    {
        return 'Please submit your timesheet';
    }

    public function body(): string
    {
        return TimesheetText::dayCount(count($this->dates)).' not submitted yet: '.TimesheetText::dates($this->dates);
    }

    public function path(): string
    {
        $dates = $this->dates;
        sort($dates);

        return '/timesheet?week='.TimesheetText::weekOf($dates[0] ?? now()->toDateString());
    }

    public function sendsMail(): bool
    {
        return true;
    }

    protected function actionText(): string
    {
        return 'Submit timesheet';
    }
}
