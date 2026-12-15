<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Utilization\UtilizationMonthDto;
use Illuminate\Http\Request;

/**
 * Figures of a person (or the totals) in one month. Durations are seconds, money is cents, percentages are integers.
 * Money is only part of the response with the resourcing:view-costs permission.
 *
 * @property UtilizationMonthDto $resource
 */
class UtilizationMonthResource extends BaseResource
{
    public function __construct(UtilizationMonthDto $resource)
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
        $month = $this->resource;
        $data = [
            /** Available capacity in the month: working days minus leave and holidays (FTE only) */
            'capacity_seconds' => $month->capacitySeconds,
            /** Capacity × target, null without target */
            'target_seconds' => $month->targetSeconds,
            /** Firm planned time on billable projects that are not internal */
            'planned_billable_seconds' => $month->plannedBillableSeconds,
            /** Firm planned time on internal projects */
            'planned_internal_seconds' => $month->plannedInternalSeconds,
            /** Tentative planned time (never counts towards planned utilization) */
            'planned_tentative_seconds' => $month->plannedTentativeSeconds,
            /** Tracked billable time that is not internal */
            'actual_billable_seconds' => $month->actualBillableSeconds,
            /** Tracked non-billable time that is not internal */
            'actual_non_billable_seconds' => $month->actualNonBillableSeconds,
            /** Tracked time on internal projects or tasks, or without a project */
            'actual_internal_seconds' => $month->actualInternalSeconds,
            /** Actual billable ÷ capacity in percent, null if the capacity is 0 or the month is in the future */
            'utilization' => $month->utilization,
            /** Firm planned billable ÷ capacity in percent, null if the capacity is 0 */
            'planned_utilization' => $month->plannedUtilization,
            /** Utilization − target in points (planned utilization − target in future months), null without target */
            'variance' => $month->variance,
            /** Month caps: tracked (past), planned (future) or the larger of both (current month); contract caps: cumulative to the end of this month. Null without a cap. */
            'contract_cap_used_seconds' => $month->contractCapUsedSeconds,
            /** Flags: under_target, over_capacity, off_plan, bench, cap_near, cap_over (always empty in totals) */
            'flags' => $month->flags,
            /** Capacity of the working days up to and including today (same leave and holiday rules): capacity_seconds in past months, 0 in future months */
            'capacity_to_date_seconds' => $month->capacityToDateSeconds,
            /** Actual billable ÷ capacity to date in percent: equal to utilization in past months, null in future months or without capacity to date */
            'utilization_to_date' => $month->utilizationToDate,
            /** Utilization to date − target in points, null without target or utilization to date */
            'variance_to_date' => $month->varianceToDate,
        ];

        if ($month->money !== null) {
            /** Revenue (billable time × the rate of each time entry), cost (all tracked time × cost rate) and margin, in cents. Parts are null when rates are missing. */
            $data['money'] = [
                'revenue' => $month->money->revenue,
                'cost' => $month->money->cost,
                'margin' => $month->money->margin,
            ];
        }

        return $data;
    }
}
