<?php

declare(strict_types=1);

namespace App\Service\Utilization;

use App\Models\Member;
use App\Models\Organization;
use App\Service\Dto\Utilization\UtilizationDigestBenchDto;
use App\Service\Dto\Utilization\UtilizationDigestCapDto;
use App\Service\Dto\Utilization\UtilizationDigestDto;
use App\Service\Dto\Utilization\UtilizationDigestPersonDto;
use App\Service\Dto\Utilization\UtilizationFiltersDto;
use App\Service\Resourcing\WeekService;
use Carbon\CarbonInterface;

/**
 * Content of the weekly utilization digest (U-D11): last week's billable utilization against target per person, the
 * people under target, the people on the bench in the next weeks and the contract caps that are near or over.
 * Placeholders are left out (they do not track time).
 */
class UtilizationDigestService
{
    /** Number of weeks after the current one that count for the bench */
    public const int BENCH_WEEKS = 4;

    public function __construct(
        private readonly UtilizationService $utilizationService,
        private readonly WeekService $weekService,
    ) {}

    /**
     * @param  Member  $viewer  A member of the organization (only used as the report viewer, $today is given)
     * @param  CarbonInterface  $today  Today in the timezone of the organization
     */
    public function digest(Organization $organization, Member $viewer, CarbonInterface $today): UtilizationDigestDto
    {
        $filters = new UtilizationFiltersDto(includePlaceholders: false);
        $thisMonday = $this->weekService->mondayOf($today);
        $lastWeek = $thisMonday->copy()->subWeek()->format(WeekService::DATE_FORMAT);
        // The bench looks at the coming weeks: the current week is mostly still ahead on a monday morning
        $benchWeeks = [];
        for ($i = 0; $i < self::BENCH_WEEKS; $i++) {
            $benchWeeks[] = $thisMonday->copy()->addWeeks($i)->format(WeekService::DATE_FORMAT);
        }
        $currentMonth = $today->format('Y-m');

        $report = $this->utilizationService->report($organization, $viewer, $currentMonth, $currentMonth, $filters, false, $today);
        $weekly = $this->utilizationService->weeklyFigures($organization, $filters, [$lastWeek, ...$benchWeeks]);

        $people = [];
        $underTarget = [];
        $bench = [];
        $caps = [];
        $teamCapacity = 0;
        $teamBillable = 0;
        $targetCapacity = 0;
        $targetSeconds = 0;
        $noFigures = ['capacity' => 0, 'planned_billable' => 0, 'actual_billable' => 0];
        foreach ($report->people as $person) {
            $figures = $weekly[$person->memberId] ?? [];
            $lastWeekFigures = $figures[$lastWeek] ?? $noFigures;
            $capacity = $lastWeekFigures['capacity'];
            $billable = $lastWeekFigures['actual_billable'];

            if ($capacity > 0 || $billable > 0) {
                $utilization = $capacity > 0 ? $this->percent($billable, $capacity) : null;
                $variance = $person->target !== null && $utilization !== null ? $utilization - $person->target : null;
                $digestPerson = new UtilizationDigestPersonDto(
                    memberId: $person->memberId,
                    name: $person->name,
                    jobTitle: $person->jobTitle,
                    department: $person->department,
                    target: $person->target,
                    capacitySeconds: $capacity,
                    billableSeconds: $billable,
                    utilization: $utilization,
                    variance: $variance,
                    isUnderTarget: $variance !== null && $variance < -UtilizationService::UNDER_TARGET_POINTS,
                );
                $people[] = $digestPerson;
                if ($digestPerson->isUnderTarget) {
                    $underTarget[] = $digestPerson;
                }
                $teamCapacity += $capacity;
                $teamBillable += $billable;
                if ($person->target !== null) {
                    $targetCapacity += $capacity;
                    $targetSeconds += intdiv($capacity * $person->target, 100);
                }
            }

            if ($person->target !== null) {
                $benchCapacity = 0;
                $benchPlanned = 0;
                foreach ($benchWeeks as $weekKey) {
                    $weekFigures = $figures[$weekKey] ?? $noFigures;
                    $benchCapacity += $weekFigures['capacity'];
                    $benchPlanned += $weekFigures['planned_billable'];
                }
                if ($benchCapacity > 0) {
                    $plannedUtilization = $this->percent($benchPlanned, $benchCapacity);
                    if ($plannedUtilization < $person->target - UtilizationService::BENCH_POINTS) {
                        $bench[] = new UtilizationDigestBenchDto(
                            memberId: $person->memberId,
                            name: $person->name,
                            target: $person->target,
                            capacitySeconds: $benchCapacity,
                            plannedBillableSeconds: $benchPlanned,
                            plannedUtilization: $plannedUtilization,
                        );
                    }
                }
            }

            $month = $person->months[$currentMonth] ?? null;
            if ($month !== null && $person->contractCapSeconds !== null && $person->contractCapPeriod !== null && $month->contractCapUsedSeconds !== null) {
                $isOver = in_array(UtilizationService::FLAG_CAP_OVER, $month->flags, true);
                if ($isOver || in_array(UtilizationService::FLAG_CAP_NEAR, $month->flags, true)) {
                    $caps[] = new UtilizationDigestCapDto(
                        memberId: $person->memberId,
                        name: $person->name,
                        capSeconds: $person->contractCapSeconds,
                        period: $person->contractCapPeriod,
                        usedSeconds: $month->contractCapUsedSeconds,
                        usedPercent: $person->contractCapSeconds > 0 ? $this->percent($month->contractCapUsedSeconds, $person->contractCapSeconds) : 100,
                        isOver: $isOver,
                    );
                }
            }
        }

        return new UtilizationDigestDto(
            organizationName: $organization->name,
            weekStart: $lastWeek,
            weekEnd: $thisMonday->copy()->subDay()->format(WeekService::DATE_FORMAT),
            benchStart: $benchWeeks[0],
            benchEnd: $thisMonday->copy()->addWeeks(self::BENCH_WEEKS)->subDay()->format(WeekService::DATE_FORMAT),
            month: $currentMonth,
            teamCapacitySeconds: $teamCapacity,
            teamBillableSeconds: $teamBillable,
            teamUtilization: $teamCapacity > 0 ? $this->percent($teamBillable, $teamCapacity) : null,
            teamTarget: $targetCapacity > 0 ? $this->percent($targetSeconds, $targetCapacity) : null,
            people: $people,
            underTarget: $underTarget,
            bench: $bench,
            caps: $caps,
        );
    }

    private function percent(int $part, int $whole): int
    {
        return (int) round($part * 100 / $whole);
    }
}
