<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Models\Organization;
use App\Service\Utilization\UtilizationSummaryService;
use Illuminate\Http\Request;

/**
 * A8: department utilization for one month or quarter. Durations are seconds, percentages integers, money cents.
 *
 * @phpstan-import-type Summary from UtilizationSummaryService
 * @phpstan-import-type SummaryFigures from UtilizationSummaryService
 *
 * @property Organization $resource
 */
class UtilizationSummaryResource extends BaseResource
{
    /**
     * @param  Summary  $summary
     */
    public function __construct(Organization $resource, private readonly array $summary)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = $this->summary;

        $people = [];
        foreach ($summary['people'] as $row) {
            $people[] = [
                /** @var string $member_id ID of the member */
                'member_id' => $row['member_id'],
                /** @var string $name Name */
                'name' => $row['name'],
                /** @var string|null $job_title Job title */
                'job_title' => $row['job_title'],
                /** @var string|null $department Department */
                'department' => $row['department'],
                /** @var string $employment_type Employment type (fte, freelance, crew) */
                'employment_type' => $row['employment_type'],
                /** @var bool $is_placeholder Whether the member is a placeholder */
                'is_placeholder' => $row['is_placeholder'],
                /** @var string|null $target_source Where the target comes from: member, job_title, department or employment_type; null without a target */
                'target_source' => $row['target_source'],
                ...$this->figures($row['figures']),
            ];
        }

        return [
            /** @var string $period Period: a month (Y-m) or a quarter (Y-Qn) */
            'period' => $summary['period'],
            /** @var 'month'|'quarter' $period_type month or quarter */
            'period_type' => $summary['period_type'],
            /** @var list<string> $months Months of the period (Y-m) */
            'months' => $summary['months'],
            /** @var list<string> $counted_months Months that count: up to and including the current month (Y-m) */
            'counted_months' => $summary['counted_months'],
            /** @var string $current_month Month of today (Y-m) */
            'current_month' => $summary['current_month'],
            /** @var bool $is_partial Whether the period is not over yet (it contains the current month or a later one) */
            'is_partial' => $summary['is_partial'],
            /** @var int $amber_points Amber band: up to this many points under the target (organization setting), red further under */
            'amber_points' => $summary['amber_points'],
            /** One row per person, sorted by department (none last), then name */
            'people' => $people,
            /** @var array{capacity_seconds: int, capacity_to_date_seconds: int, billable_seconds: int, non_billable_seconds: int, internal_seconds: int, tracked_seconds: int, planned_billable_seconds: int, utilization: int|null, utilization_to_date: int|null, target: int|null, variance: int|null, variance_to_date: int|null, band: 'green'|'amber'|'red'|'none', money?: array{revenue: int|null, cost: int|null, margin: int|null}} $totals Totals over the people shown; the target is the capacity-weighted target of the people with a target */
            'totals' => $this->figures($summary['totals']),
        ];
    }

    /**
     * @param  SummaryFigures  $figures
     * @return array<string, mixed>
     */
    private function figures(array $figures): array
    {
        $data = [
            /** @var int $capacity_seconds Available capacity of the counted months */
            'capacity_seconds' => $figures['capacity_seconds'],
            /** @var int $capacity_to_date_seconds Capacity of the counted days up to and including today: equal to capacity_seconds once the period is over */
            'capacity_to_date_seconds' => $figures['capacity_to_date_seconds'],
            /** @var int $billable_seconds Tracked billable time that is not internal */
            'billable_seconds' => $figures['billable_seconds'],
            /** @var int $non_billable_seconds Tracked non-billable time, including internal time (billable + non-billable = all tracked time) */
            'non_billable_seconds' => $figures['non_billable_seconds'],
            /** @var int $internal_seconds Internal part of the non-billable time (internal projects or tasks, time without a project) */
            'internal_seconds' => $figures['internal_seconds'],
            /** @var int $tracked_seconds All tracked time */
            'tracked_seconds' => $figures['tracked_seconds'],
            /** @var int $planned_billable_seconds Firm planned billable time of every month of the period */
            'planned_billable_seconds' => $figures['planned_billable_seconds'],
            /** @var int|null $utilization Billable utilization in percent (billable ÷ capacity), null without capacity */
            'utilization' => $figures['utilization'],
            /** @var int|null $utilization_to_date Billable ÷ capacity to date in percent, null without capacity to date; equal to utilization once the period is over */
            'utilization_to_date' => $figures['utilization_to_date'],
            /** @var int|null $target Billable utilization target in percent, null without a target */
            'target' => $figures['target'],
            /** @var int|null $variance Utilization − target in points, null without utilization or target */
            'variance' => $figures['variance'],
            /** @var int|null $variance_to_date Utilization to date − target in points, null without utilization to date or target */
            'variance_to_date' => $figures['variance_to_date'],
            /** @var 'green'|'amber'|'red'|'none' $band Of the utilization to date: green (at or above target), amber (up to amber_points under), red (further under), none (no target or capacity) */
            'band' => $figures['band'],
            /** @var array{revenue: int|null, cost: int|null, margin: int|null} $money Revenue (billable amount of the time entries), cost and margin in cents, only with resourcing:view-costs; null parts when a rate is missing */
            'money' => $this->when($figures['money'] !== null, $figures['money']),
        ];

        return $data;
    }
}
