<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Service\Utilization\UtilizationSummaryService;
use Illuminate\Http\Request;

/**
 * A8: department utilization for one month or quarter. Durations are seconds, percentages integers, money cents.
 *
 * @phpstan-import-type Summary from UtilizationSummaryService
 * @phpstan-import-type SummaryFigures from UtilizationSummaryService
 */
class UtilizationSummaryResource extends BaseResource
{
    /**
     * @param  Summary  $summary
     */
    public function __construct(private readonly array $summary)
    {
        parent::__construct($summary);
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
                /** ID of the member */
                'member_id' => $row['member_id'],
                /** Name */
                'name' => $row['name'],
                /** Job title */
                'job_title' => $row['job_title'],
                /** Department */
                'department' => $row['department'],
                /** Employment type (fte, freelance, crew) */
                'employment_type' => $row['employment_type'],
                /** Whether the member is a placeholder */
                'is_placeholder' => $row['is_placeholder'],
                /** Where the target comes from: member, job_title, department or employment_type; null without a target */
                'target_source' => $row['target_source'],
                ...$this->figures($row['figures']),
            ];
        }

        return [
            /** Period: a month (Y-m) or a quarter (Y-Qn) */
            'period' => $summary['period'],
            /** month or quarter */
            'period_type' => $summary['period_type'],
            /** @var list<string> $months Months of the period (Y-m) */
            'months' => $summary['months'],
            /** @var list<string> $counted_months Months that count: up to and including the current month (Y-m) */
            'counted_months' => $summary['counted_months'],
            /** Month of today (Y-m) */
            'current_month' => $summary['current_month'],
            /** Whether the period is not over yet (it contains the current month or a later one) */
            'is_partial' => $summary['is_partial'],
            /** Amber band: up to this many points under the target (organization setting), red further under */
            'amber_points' => $summary['amber_points'],
            /** One row per person, sorted by department (none last), then name */
            'people' => $people,
            /** Totals over the people shown; the target is the capacity-weighted target of the people with a target */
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
            /** Available capacity of the counted months */
            'capacity_seconds' => $figures['capacity_seconds'],
            /** Tracked billable time that is not internal */
            'billable_seconds' => $figures['billable_seconds'],
            /** Tracked non-billable time, including internal time (billable + non-billable = all tracked time) */
            'non_billable_seconds' => $figures['non_billable_seconds'],
            /** Internal part of the non-billable time (internal projects or tasks, time without a project) */
            'internal_seconds' => $figures['internal_seconds'],
            /** All tracked time */
            'tracked_seconds' => $figures['tracked_seconds'],
            /** Firm planned billable time of every month of the period */
            'planned_billable_seconds' => $figures['planned_billable_seconds'],
            /** Billable utilization in percent (billable ÷ capacity), null without capacity */
            'utilization' => $figures['utilization'],
            /** Billable utilization target in percent, null without a target */
            'target' => $figures['target'],
            /** Utilization − target in points, null without utilization or target */
            'variance' => $figures['variance'],
            /** green (at or above target), amber (up to amber_points under), red (further under), none (no target or capacity) */
            'band' => $figures['band'],
        ];
        if ($figures['money'] !== null) {
            /** Revenue (billable amount of the time entries), cost and margin in cents, only with resourcing:view-costs; null parts when a rate is missing */
            $data['money'] = $figures['money'];
        }

        return $data;
    }
}
