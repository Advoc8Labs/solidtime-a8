<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class TimesheetDayLockedApiException extends ApiException
{
    public const string KEY = 'timesheet_day_locked';

    /**
     * Report the exception.
     *
     * @return bool true means the exception handler will not report it again
     */
    public function report(): bool
    {
        return true;
    }
}
