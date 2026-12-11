<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use Illuminate\Support\Carbon;

/**
 * Helpers for month inputs (Y-m) of the utilization requests.
 */
trait UtilizationMonthRules
{
    /**
     * The month (Y-m) of the input, null if it is missing or not a valid month.
     */
    protected function monthInput(string $key): ?string
    {
        $value = $this->input($key);
        if (! is_string($value) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * Number of months from the first to the second month (0 for the same month).
     */
    protected function monthsBetween(string $from, string $to): int
    {
        $fromDate = Carbon::parse($from.'-01', 'UTC');
        $toDate = Carbon::parse($to.'-01', 'UTC');

        return ($toDate->year - $fromDate->year) * 12 + ($toDate->month - $fromDate->month);
    }
}
