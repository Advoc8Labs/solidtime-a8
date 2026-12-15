<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\EmploymentType;
use App\Enums\Weekday;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\OrganizationHoliday;
use App\Service\Dto\Resourcing\WeekCapacityDto;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Capacity of members per ISO week (D8): the weekly capacity spread over the working days of the member,
 * minus days of leave, minus organization holidays (FTE only), and zero outside the availability window.
 */
class CapacityService
{
    public function __construct(
        private readonly WeekService $weekService,
    ) {}

    /**
     * Available seconds of the member in the week that contains the date.
     */
    public function capacityFor(Member $member, CarbonInterface $week): int
    {
        $weekKey = $this->weekService->weekKey($week);

        return $this->capacitiesFor([$member], [$weekKey])[$member->getKey()][$weekKey]->seconds;
    }

    /**
     * Capacity of many members in many weeks. Needs at most two queries (leaves and holidays),
     * independent of the number of members and weeks.
     *
     * @param  iterable<Member>  $members
     * @param  iterable<CarbonInterface|string>  $weeks  Any day of the week, or a Y-m-d date
     * @return array<string, array<string, WeekCapacityDto>> Keyed by member ID, then by week key (Y-m-d of the monday)
     */
    public function capacitiesFor(iterable $members, iterable $weeks): array
    {
        $memberList = [];
        foreach ($members as $member) {
            $memberList[] = $member;
        }
        $weekKeys = [];
        foreach ($weeks as $week) {
            $date = is_string($week) ? Carbon::parse($week, 'UTC') : $week;
            $weekKeys[$this->weekService->weekKey($date)] = true;
        }
        $weekKeys = array_keys($weekKeys);
        sort($weekKeys);
        if (count($memberList) === 0 || count($weekKeys) === 0) {
            return [];
        }

        $rangeStart = Carbon::parse($weekKeys[0], 'UTC');
        $rangeEnd = Carbon::parse($weekKeys[count($weekKeys) - 1], 'UTC')->addDays(6);

        $leaveDays = $this->leaveDaysByMember($memberList, $rangeStart, $rangeEnd);
        $holidayDays = $this->holidayDaysByOrganization($memberList, $rangeStart, $rangeEnd);

        $result = [];
        foreach ($memberList as $member) {
            $memberId = $member->getKey();
            $weeklyCapacity = $member->effectiveWeeklyCapacity();
            // ISO day numbers: 1 is monday, 7 is sunday
            $isoWorkingDays = array_map(fn (Weekday $day): int => $day->carbonWeekDay() === 0 ? 7 : $day->carbonWeekDay(), $member->effectiveWorkingDays());
            $isoWorkingDays = array_values(array_unique($isoWorkingDays));
            $workingDaysPerWeek = count($isoWorkingDays);
            $availableFrom = $member->available_from?->format(WeekService::DATE_FORMAT);
            $availableUntil = $member->available_until?->format(WeekService::DATE_FORMAT);
            $memberLeaveDays = $leaveDays[$memberId] ?? [];
            $memberHolidayDays = $member->employment_type === EmploymentType::Fte
                ? ($holidayDays[$member->organization_id] ?? [])
                : [];

            foreach ($weekKeys as $weekKey) {
                $monday = Carbon::parse($weekKey, 'UTC');
                $available = 0;
                $leave = 0;
                $holiday = 0;
                foreach ($isoWorkingDays as $isoDay) {
                    $day = $monday->copy()->addDays($isoDay - 1)->format(WeekService::DATE_FORMAT);
                    if (($availableFrom !== null && $day < $availableFrom) || ($availableUntil !== null && $day > $availableUntil)) {
                        continue;
                    }
                    if (isset($memberLeaveDays[$day])) {
                        $leave++;

                        continue;
                    }
                    if (isset($memberHolidayDays[$day])) {
                        $holiday++;

                        continue;
                    }
                    $available++;
                }
                $seconds = $workingDaysPerWeek === 0 ? 0 : intdiv($weeklyCapacity * $available, $workingDaysPerWeek);
                $result[$memberId][$weekKey] = new WeekCapacityDto($seconds, $workingDaysPerWeek, $available, $leave, $holiday);
            }
        }

        return $result;
    }

    /**
     * Available seconds of many members per calendar month (utilization, U-D3): the same rules as the weekly capacity,
     * counted per day. A day is available if it is a working day of the member, inside the availability window, not on
     * leave, and not an organization holiday (FTE only). Each available day is worth weekly capacity ÷ working days per
     * week. Needs at most two queries (leaves and holidays), independent of the number of members and months.
     *
     * A8: with $lastDay, only the days up to and including that day count (capacity to date of a month that is not
     * over yet); months after it have no capacity.
     *
     * @param  iterable<Member>  $members
     * @param  list<string>  $monthKeys  Months (Y-m)
     * @param  string|null  $lastDay  Last day that counts (Y-m-d), null for whole months
     * @return array<string, array<string, int>> Keyed by member ID, then by month key; every member and month is set
     */
    public function capacitiesByMonth(iterable $members, array $monthKeys, ?string $lastDay = null): array
    {
        $memberList = [];
        foreach ($members as $member) {
            $memberList[] = $member;
        }
        $monthKeys = array_values(array_unique($monthKeys));
        sort($monthKeys);
        if (count($memberList) === 0 || count($monthKeys) === 0) {
            return [];
        }

        $rangeStart = Carbon::parse($monthKeys[0].'-01', 'UTC');
        $rangeEnd = Carbon::parse($monthKeys[count($monthKeys) - 1].'-01', 'UTC')->endOfMonth()->startOfDay();
        if ($lastDay !== null) {
            $lastDayDate = Carbon::parse($lastDay, 'UTC')->startOfDay();
            if ($lastDayDate->lt($rangeEnd)) {
                $rangeEnd = $lastDayDate->lt($rangeStart) ? $rangeStart->copy() : $lastDayDate;
            }
        }

        $leaveDays = $this->leaveDaysByMember($memberList, $rangeStart, $rangeEnd);
        $holidayDays = $this->holidayDaysByOrganization($memberList, $rangeStart, $rangeEnd);

        $result = [];
        foreach ($memberList as $member) {
            $memberId = $member->getKey();
            $weeklyCapacity = $member->effectiveWeeklyCapacity();
            $isoWorkingDays = [];
            foreach ($member->effectiveWorkingDays() as $weekday) {
                // ISO day numbers: 1 is monday, 7 is sunday
                $isoWorkingDays[$weekday->carbonWeekDay() === 0 ? 7 : $weekday->carbonWeekDay()] = true;
            }
            $workingDaysPerWeek = count($isoWorkingDays);
            $availableFrom = $member->available_from?->format(WeekService::DATE_FORMAT);
            $availableUntil = $member->available_until?->format(WeekService::DATE_FORMAT);
            $memberLeaveDays = $leaveDays[$memberId] ?? [];
            $memberHolidayDays = $member->employment_type === EmploymentType::Fte
                ? ($holidayDays[$member->organization_id] ?? [])
                : [];

            foreach ($monthKeys as $monthKey) {
                $current = Carbon::parse($monthKey.'-01', 'UTC');
                $daysInMonth = $current->daysInMonth;
                $available = 0;
                for ($i = 0; $i < $daysInMonth; $i++) {
                    $day = $current->format(WeekService::DATE_FORMAT);
                    $isoDay = $current->dayOfWeekIso;
                    $current->addDay();
                    if ($lastDay !== null && $day > $lastDay) {
                        break;
                    }
                    if (! isset($isoWorkingDays[$isoDay])) {
                        continue;
                    }
                    if (($availableFrom !== null && $day < $availableFrom) || ($availableUntil !== null && $day > $availableUntil)) {
                        continue;
                    }
                    if (isset($memberLeaveDays[$day]) || isset($memberHolidayDays[$day])) {
                        continue;
                    }
                    $available++;
                }
                $result[$memberId][$monthKey] = $workingDaysPerWeek === 0 ? 0 : intdiv($weeklyCapacity * $available, $workingDaysPerWeek);
            }
        }

        return $result;
    }

    /**
     * Days covered by a leave, per member, limited to the range.
     *
     * @param  list<Member>  $members
     * @return array<string, array<string, true>> Keyed by member ID, then by date (Y-m-d)
     */
    private function leaveDaysByMember(array $members, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        $memberIds = array_map(fn (Member $member): string => $member->getKey(), $members);
        $leaves = MemberLeave::query()
            ->whereIn('member_id', $memberIds)
            ->overlapping($rangeStart, $rangeEnd)
            ->get(['member_id', 'starts_on', 'ends_on']);

        $days = [];
        foreach ($leaves as $leave) {
            $current = ($leave->starts_on->gt($rangeStart) ? $leave->starts_on : $rangeStart)->copy();
            $last = ($leave->ends_on->lt($rangeEnd) ? $leave->ends_on : $rangeEnd)->copy();
            while ($current->lte($last)) {
                $days[$leave->member_id][$current->format(WeekService::DATE_FORMAT)] = true;
                $current->addDay();
            }
        }

        return $days;
    }

    /**
     * Organization holidays in the range, per organization. Skips the query if no member is FTE.
     *
     * @param  list<Member>  $members
     * @return array<string, array<string, true>> Keyed by organization ID, then by date (Y-m-d)
     */
    private function holidayDaysByOrganization(array $members, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        $organizationIds = [];
        foreach ($members as $member) {
            if ($member->employment_type === EmploymentType::Fte) {
                $organizationIds[$member->organization_id] = true;
            }
        }
        if (count($organizationIds) === 0) {
            return [];
        }
        $holidays = OrganizationHoliday::query()
            ->whereIn('organization_id', array_keys($organizationIds))
            ->where('date', '>=', $rangeStart->toDateString())
            ->where('date', '<=', $rangeEnd->toDateString())
            ->get(['organization_id', 'date']);

        $days = [];
        foreach ($holidays as $holiday) {
            $days[$holiday->organization_id][$holiday->date->format(WeekService::DATE_FORMAT)] = true;
        }

        return $days;
    }
}
