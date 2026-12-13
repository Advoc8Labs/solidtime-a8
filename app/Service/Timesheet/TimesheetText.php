<?php

declare(strict_types=1);

namespace App\Service\Timesheet;

use Illuminate\Support\Carbon;

/**
 * Short texts about timesheet days, for notifications and emails
 */
class TimesheetText
{
    /**
     * "Mon 8 Dec" for one date, "Mon 8 Dec – Fri 12 Dec" for consecutive dates, otherwise a list
     *
     * @param  array<int, string>  $dates  Y-m-d
     */
    public static function dates(array $dates): string
    {
        $dates = array_values(array_unique($dates));
        sort($dates);
        if ($dates === []) {
            return '';
        }
        $format = fn (string $date): string => Carbon::parse($date)->format('D j M');
        if (count($dates) === 1) {
            return $format($dates[0]);
        }
        $consecutive = true;
        for ($i = 1; $i < count($dates); $i++) {
            if (Carbon::parse($dates[$i - 1])->addDay()->toDateString() !== $dates[$i]) {
                $consecutive = false;
                break;
            }
        }
        if ($consecutive) {
            return $format($dates[0]).' – '.$format($dates[count($dates) - 1]);
        }

        return implode(', ', array_map($format, $dates));
    }

    /**
     * "1 day" or "5 days"
     */
    public static function dayCount(int $count): string
    {
        return $count.' '.($count === 1 ? 'day' : 'days');
    }

    /**
     * "7h 30m", "8h" or "45m"
     */
    public static function duration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        if ($hours === 0) {
            return $minutes.'m';
        }

        return $minutes === 0 ? $hours.'h' : $hours.'h '.$minutes.'m';
    }

    /**
     * Monday (Y-m-d) of the week of the date
     */
    public static function weekOf(string $date): string
    {
        return Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
    }
}
