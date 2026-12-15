<?php

declare(strict_types=1);

namespace App\Service\Utilization;

use App\Models\Member;
use App\Models\Organization;
use App\Service\Dto\Utilization\UtilizationFiltersDto;
use App\Service\Dto\Utilization\UtilizationMonthDto;
use App\Service\Dto\Utilization\UtilizationPersonDto;
use Carbon\CarbonInterface;

/**
 * A8: department utilization for one period (a month or a quarter), one row per person.
 *
 * Built on the monthly utilization report (UtilizationService), so the figures are the same as in the grid:
 * - Capacity is the available capacity (working days, leaves, holidays, availability window).
 * - Billable is tracked billable time that is not internal. Non-billable is tracked non-billable time plus internal time
 *   (internal projects or tasks, and time without a project); internal is also given on its own.
 * - Utilization is billable ÷ capacity over the months of the period up to and including the current month; future
 *   months of the period do not count (is_partial tells when the period is not over yet).
 * - A8: utilization to date is billable ÷ capacity to date (capacity of the working days up to and including today),
 *   so a period that is not over yet is also measured against the time that could have been tracked so far. It equals
 *   the utilization once the period is over.
 * - Band: green at or above the target, amber up to utilization_amber_points under it (organization setting, 10 by
 *   default), red further under, none without target or capacity. A8: the band uses the utilization to date.
 *
 * @phpstan-type SummaryMoney array{revenue: int|null, cost: int|null, margin: int|null}
 * @phpstan-type SummaryFigures array{
 *     capacity_seconds: int,
 *     capacity_to_date_seconds: int,
 *     billable_seconds: int,
 *     non_billable_seconds: int,
 *     internal_seconds: int,
 *     tracked_seconds: int,
 *     planned_billable_seconds: int,
 *     utilization: int|null,
 *     utilization_to_date: int|null,
 *     target: int|null,
 *     variance: int|null,
 *     variance_to_date: int|null,
 *     band: string,
 *     money: SummaryMoney|null,
 * }
 * @phpstan-type SummaryRow array{
 *     member_id: string,
 *     name: string,
 *     job_title: string|null,
 *     department: string|null,
 *     employment_type: string,
 *     is_placeholder: bool,
 *     target_source: string|null,
 *     figures: SummaryFigures,
 * }
 * @phpstan-type SummaryProject array{
 *     project_id: string|null,
 *     name: string,
 *     color: string|null,
 *     client_name: string|null,
 *     is_internal: bool,
 *     is_billable: bool,
 *     planned_seconds: int,
 *     billable_seconds: int,
 *     non_billable_seconds: int,
 *     internal_seconds: int,
 * }
 * @phpstan-type Summary array{
 *     period: string,
 *     period_type: string,
 *     months: list<string>,
 *     counted_months: list<string>,
 *     current_month: string,
 *     is_partial: bool,
 *     amber_points: int,
 *     people: list<SummaryRow>,
 *     totals: SummaryFigures,
 * }
 */
class UtilizationSummaryService
{
    public const string BAND_GREEN = 'green';

    public const string BAND_AMBER = 'amber';

    public const string BAND_RED = 'red';

    public const string BAND_NONE = 'none';

    public const string PERIOD_MONTH = 'month';

    public const string PERIOD_QUARTER = 'quarter';

    public function __construct(
        private readonly UtilizationService $utilizationService,
    ) {}

    /**
     * Months (Y-m) of a period: "2026-11" is one month, "2026-Q4" a quarter.
     *
     * @return non-empty-list<string>
     */
    public function monthsOfPeriod(string $period): array
    {
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $matches) === 1) {
            $firstMonth = ((int) $matches[2] - 1) * 3 + 1;
            $from = sprintf('%s-%02d', $matches[1], $firstMonth);
            $to = sprintf('%s-%02d', $matches[1], $firstMonth + 2);

            return $this->utilizationService->monthKeysBetween($from, $to);
        }

        return [$period];
    }

    public function periodType(string $period): string
    {
        return str_contains($period, 'Q') ? self::PERIOD_QUARTER : self::PERIOD_MONTH;
    }

    /**
     * One row per person of the filters for the period, plus totals.
     *
     * @return Summary
     */
    public function summary(
        Organization $organization,
        Member $viewer,
        string $period,
        UtilizationFiltersDto $filters,
        bool $withCosts,
        CarbonInterface $today,
    ): array {
        $months = $this->monthsOfPeriod($period);
        $currentMonth = $today->format('Y-m');
        $countedMonths = array_values(array_filter($months, fn (string $month): bool => $month <= $currentMonth));
        $amberPoints = $organization->utilization_amber_points;

        $report = $this->utilizationService->report(
            $organization,
            $viewer,
            $months[0],
            $months[count($months) - 1],
            $filters,
            $withCosts,
            $today,
        );

        $people = [];
        $totals = $this->emptySums($withCosts);
        $targetCapacity = 0;
        $targetSeconds = 0;
        foreach ($report->people as $person) {
            $sums = $this->sumMonths($person, $months, $countedMonths, $withCosts);
            $figures = $this->figures($sums, $person->target, $amberPoints, $withCosts);
            $people[] = [
                'member_id' => $person->memberId,
                'name' => $person->name,
                'job_title' => $person->jobTitle,
                'department' => $person->department,
                'employment_type' => $person->employmentType,
                'is_placeholder' => $person->isPlaceholder,
                'target_source' => $person->targetSource,
                'figures' => $figures,
            ];
            $totals = $this->addSums($totals, $sums);
            if ($person->target !== null) {
                $targetCapacity += $sums['capacity'];
                $targetSeconds += intdiv($sums['capacity'] * $person->target, 100);
            }
        }
        // The total target is the capacity-weighted target of the people with a target
        $totalTarget = $targetCapacity > 0 ? (int) round($targetSeconds * 100 / $targetCapacity) : null;

        return [
            'period' => $period,
            'period_type' => $this->periodType($period),
            'months' => $months,
            'counted_months' => $countedMonths,
            'current_month' => $currentMonth,
            'is_partial' => $months[count($months) - 1] >= $currentMonth,
            'amber_points' => $amberPoints,
            'people' => $people,
            'totals' => $this->figures($totals, $totalTarget, $amberPoints, $withCosts),
        ];
    }

    /**
     * Hours by project of one person over the period (the drill-down of a row): planned firm time and tracked time
     * per project, time without a project as one row, most time first.
     *
     * @return list<SummaryProject>
     */
    public function memberProjects(Organization $organization, Member $member, string $period, CarbonInterface $today): array
    {
        /** @var array<string, SummaryProject> $projects */
        $projects = [];
        foreach ($this->monthsOfPeriod($period) as $month) {
            $detail = $this->utilizationService->memberDetail($organization, $member, $month, false, $today);
            foreach ($detail->projects as $project) {
                $row = $projects[$project->projectId] ?? [
                    'project_id' => $project->projectId,
                    'name' => $project->name,
                    'color' => $project->color,
                    'client_name' => $project->clientName,
                    'is_internal' => $project->isInternal,
                    'is_billable' => $project->isBillable,
                    'planned_seconds' => 0,
                    'billable_seconds' => 0,
                    'non_billable_seconds' => 0,
                    'internal_seconds' => 0,
                ];
                $row['planned_seconds'] += $project->plannedFirmSeconds;
                $row['billable_seconds'] += $project->actualBillableSeconds;
                $row['non_billable_seconds'] += $project->actualNonBillableSeconds;
                $row['internal_seconds'] += $project->actualInternalSeconds;
                $projects[$project->projectId] = $row;
            }
            if ($detail->noProjectSeconds > 0) {
                $row = $projects[''] ?? [
                    'project_id' => null,
                    'name' => 'No project',
                    'color' => null,
                    'client_name' => null,
                    'is_internal' => true,
                    'is_billable' => false,
                    'planned_seconds' => 0,
                    'billable_seconds' => 0,
                    'non_billable_seconds' => 0,
                    'internal_seconds' => 0,
                ];
                $row['internal_seconds'] += $detail->noProjectSeconds;
                $projects[''] = $row;
            }
        }

        $list = array_values($projects);
        usort($list, function (array $a, array $b): int {
            $totalA = $a['billable_seconds'] + $a['non_billable_seconds'] + $a['internal_seconds'];
            $totalB = $b['billable_seconds'] + $b['non_billable_seconds'] + $b['internal_seconds'];
            if ($totalA !== $totalB) {
                return $totalB <=> $totalA;
            }
            if ($a['planned_seconds'] !== $b['planned_seconds']) {
                return $b['planned_seconds'] <=> $a['planned_seconds'];
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return $list;
    }

    /**
     * Band of a utilization against a target.
     */
    public static function band(?int $utilization, ?int $target, int $amberPoints): string
    {
        if ($utilization === null || $target === null) {
            return self::BAND_NONE;
        }
        if ($utilization >= $target) {
            return self::BAND_GREEN;
        }
        if ($utilization >= $target - $amberPoints) {
            return self::BAND_AMBER;
        }

        return self::BAND_RED;
    }

    /**
     * @return array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}
     */
    private function emptySums(bool $withCosts): array
    {
        return [
            'capacity' => 0,
            'capacity_to_date' => 0,
            'billable' => 0,
            'non_billable' => 0,
            'internal' => 0,
            'planned_billable' => 0,
            'revenue' => $withCosts ? 0 : null,
            'cost' => $withCosts ? 0 : null,
        ];
    }

    /**
     * Tracked time and capacity of the counted months, planned billable time of every month of the period.
     *
     * @param  list<string>  $months
     * @param  list<string>  $countedMonths
     * @return array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}
     */
    private function sumMonths(UtilizationPersonDto $person, array $months, array $countedMonths, bool $withCosts): array
    {
        $sums = $this->emptySums($withCosts);
        foreach ($months as $month) {
            $figures = $person->months[$month] ?? null;
            if (! $figures instanceof UtilizationMonthDto) {
                continue;
            }
            $sums['planned_billable'] += $figures->plannedBillableSeconds;
            if (! in_array($month, $countedMonths, true)) {
                continue;
            }
            $sums['capacity'] += $figures->capacitySeconds;
            $sums['capacity_to_date'] += $figures->capacityToDateSeconds;
            $sums['billable'] += $figures->actualBillableSeconds;
            $sums['non_billable'] += $figures->actualNonBillableSeconds;
            $sums['internal'] += $figures->actualInternalSeconds;
            if ($withCosts && $figures->money !== null) {
                // A missing rate makes the sum unknown (null), like the monthly figures
                $sums['revenue'] = $sums['revenue'] !== null && $figures->money->revenue !== null ? $sums['revenue'] + $figures->money->revenue : null;
                $sums['cost'] = $sums['cost'] !== null && $figures->money->cost !== null ? $sums['cost'] + $figures->money->cost : null;
            }
        }

        return $sums;
    }

    /**
     * @param  array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}  $a
     * @param  array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}  $b
     * @return array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}
     */
    private function addSums(array $a, array $b): array
    {
        return [
            'capacity' => $a['capacity'] + $b['capacity'],
            'capacity_to_date' => $a['capacity_to_date'] + $b['capacity_to_date'],
            'billable' => $a['billable'] + $b['billable'],
            'non_billable' => $a['non_billable'] + $b['non_billable'],
            'internal' => $a['internal'] + $b['internal'],
            'planned_billable' => $a['planned_billable'] + $b['planned_billable'],
            'revenue' => $a['revenue'] !== null && $b['revenue'] !== null ? $a['revenue'] + $b['revenue'] : null,
            'cost' => $a['cost'] !== null && $b['cost'] !== null ? $a['cost'] + $b['cost'] : null,
        ];
    }

    /**
     * @param  array{capacity: int, capacity_to_date: int, billable: int, non_billable: int, internal: int, planned_billable: int, revenue: int|null, cost: int|null}  $sums
     * @return SummaryFigures
     */
    private function figures(array $sums, ?int $target, int $amberPoints, bool $withCosts): array
    {
        $utilization = $sums['capacity'] > 0 ? (int) round($sums['billable'] * 100 / $sums['capacity']) : null;
        $variance = $utilization !== null && $target !== null ? $utilization - $target : null;
        $utilizationToDate = $sums['capacity_to_date'] > 0 ? (int) round($sums['billable'] * 100 / $sums['capacity_to_date']) : null;
        $varianceToDate = $utilizationToDate !== null && $target !== null ? $utilizationToDate - $target : null;

        return [
            'capacity_seconds' => $sums['capacity'],
            'capacity_to_date_seconds' => $sums['capacity_to_date'],
            'billable_seconds' => $sums['billable'],
            // Non-billable includes internal time, so billable + non-billable is all tracked time
            'non_billable_seconds' => $sums['non_billable'] + $sums['internal'],
            'internal_seconds' => $sums['internal'],
            'tracked_seconds' => $sums['billable'] + $sums['non_billable'] + $sums['internal'],
            'planned_billable_seconds' => $sums['planned_billable'],
            'utilization' => $utilization,
            'utilization_to_date' => $utilizationToDate,
            'target' => $target,
            'variance' => $variance,
            'variance_to_date' => $varianceToDate,
            'band' => self::band($utilizationToDate, $target, $amberPoints),
            'money' => $withCosts ? [
                'revenue' => $sums['revenue'],
                'cost' => $sums['cost'],
                'margin' => $sums['revenue'] !== null && $sums['cost'] !== null ? $sums['revenue'] - $sums['cost'] : null,
            ] : null,
        ];
    }
}
