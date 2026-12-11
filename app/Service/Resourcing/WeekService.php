<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Helpers for ISO weeks (monday to sunday). A week is always identified by the date of its monday (D13).
 */
class WeekService
{
    public const string DATE_FORMAT = 'Y-m-d';

    /**
     * Monday of the ISO week that contains the date, at midnight. The timezone of the date is kept.
     */
    public function mondayOf(CarbonInterface $date): Carbon
    {
        return Carbon::instance($date)->copy()->startOfDay()->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * Key of the week that contains the date, the date of its monday (Y-m-d).
     */
    public function weekKey(CarbonInterface $date): string
    {
        return $this->mondayOf($date)->format(self::DATE_FORMAT);
    }

    public function isMonday(CarbonInterface $date): bool
    {
        return $date->dayOfWeekIso === 1;
    }

    /**
     * Mondays of all weeks that contain at least one day between the two dates (both included).
     *
     * @return list<Carbon>
     */
    public function weeksBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        $current = $this->mondayOf($from);
        $last = $this->mondayOf($to);
        if ($current->gt($last)) {
            throw new InvalidArgumentException('The start of the range must not be after its end');
        }
        $weeks = [];
        while ($current->lte($last)) {
            $weeks[] = $current->copy();
            $current->addWeek();
        }

        return $weeks;
    }

    /**
     * Keys (Y-m-d of the monday) of all weeks that contain at least one day between the two dates (both included).
     *
     * @return list<string>
     */
    public function weekKeysBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        return array_map(fn (Carbon $week): string => $week->format(self::DATE_FORMAT), $this->weeksBetween($from, $to));
    }

    /**
     * Mondays of the weeks that belong to a month. A week belongs to the month its monday is in,
     * so every week belongs to exactly one month (used by the month view of the plan).
     *
     * @return list<Carbon>
     */
    public function weeksInMonth(int $year, int $month): array
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid month');
        }
        $current = Carbon::parse(sprintf('%04d-%02d-01', $year, $month), 'UTC');
        while ($current->dayOfWeekIso !== 1) {
            $current->addDay();
        }
        $weeks = [];
        while ($current->month === $month) {
            $weeks[] = $current->copy();
            $current->addWeek();
        }

        return $weeks;
    }

    /**
     * Splits seconds evenly over a number of weeks. Every week but the last gets the same amount in whole minutes,
     * the last week gets the remainder, so the sum is always exactly the given seconds.
     *
     * @return list<int>
     */
    public function evenSplit(int $seconds, int $weeks): array
    {
        if ($weeks < 1) {
            throw new InvalidArgumentException('The number of weeks has to be at least 1');
        }
        if ($seconds < 0) {
            throw new InvalidArgumentException('Seconds must not be negative');
        }
        $perWeek = intdiv(intdiv($seconds, 60), $weeks) * 60;
        $split = array_fill(0, $weeks, $perWeek);
        $split[$weeks - 1] = $seconds - $perWeek * ($weeks - 1);

        return array_values($split);
    }

    /**
     * Splits seconds evenly over the given weeks, keyed by week key (see evenSplit).
     *
     * @param  list<string>  $weekKeys
     * @return array<string, int>
     */
    public function evenSplitOverWeeks(int $seconds, array $weekKeys): array
    {
        $split = $this->evenSplit($seconds, count($weekKeys));

        return array_combine($weekKeys, $split);
    }
}
