<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Utilization\UtilizationReportDto;
use Illuminate\Http\Request;

/**
 * The utilization report: people × months and the totals per month.
 *
 * @property UtilizationReportDto $resource
 */
class UtilizationReportResource extends BaseResource
{
    public function __construct(UtilizationReportDto $resource)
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
        $people = [];
        foreach ($this->resource->people as $person) {
            $people[] = new UtilizationPersonResource($person);
        }

        $totals = [];
        foreach ($this->resource->totals as $monthKey => $month) {
            $totals[$monthKey] = new UtilizationMonthResource($month);
        }

        return [
            /** Months of the report (Y-m) */
            'months' => $this->resource->months,
            /** Month of today (Y-m) */
            'current_month' => $this->resource->currentMonth,
            /** People sorted by department (nulls last), then name */
            'people' => $people,
            /** Figures summed over the people shown, keyed by month (Y-m); utilization = Σ billable ÷ Σ capacity; no flags */
            'totals' => $totals,
        ];
    }
}
