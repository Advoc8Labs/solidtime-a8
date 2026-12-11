<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Utilization\UtilizationPersonDto;
use Illuminate\Http\Request;

/**
 * A person of the utilization report: target, contract cap, plan accuracy and, in the report, the month figures.
 *
 * @property UtilizationPersonDto $resource
 */
class UtilizationPersonResource extends BaseResource
{
    public function __construct(
        UtilizationPersonDto $resource,
        private readonly bool $withMonths = true,
    ) {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $person = $this->resource;
        $contractCap = null;
        if ($person->contractCapSeconds !== null && $person->contractCapPeriod !== null) {
            $contractCap = [
                'seconds' => $person->contractCapSeconds,
                'period' => $person->contractCapPeriod,
            ];
        }

        $data = [
            'member_id' => $person->memberId,
            'name' => $person->name,
            'job_title' => $person->jobTitle,
            'department' => $person->department,
            /** fte, freelance or crew */
            'employment_type' => $person->employmentType,
            'is_placeholder' => $person->isPlaceholder,
            /** Billable utilization target in percent, null without target */
            'target' => $person->target,
            /** Where the target comes from: member, job_title, department or employment_type; null without target */
            'target_source' => $person->targetSource,
            /** Contract cap: seconds per period (month or contract), null without a cap */
            'contract_cap' => $contractCap,
            /** Plan accuracy in percent over the completed weeks, null if nothing was planned */
            'plan_accuracy' => $person->planAccuracy,
        ];

        if ($this->withMonths) {
            $months = [];
            foreach ($person->months as $monthKey => $month) {
                $months[$monthKey] = new UtilizationMonthResource($month);
            }
            /** Figures keyed by month (Y-m) */
            $data['months'] = $months;
        }

        return $data;
    }
}
