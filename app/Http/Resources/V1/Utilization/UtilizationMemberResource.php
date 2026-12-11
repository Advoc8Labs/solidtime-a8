<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Utilization\UtilizationMemberDetailDto;
use Illuminate\Http\Request;

/**
 * One person in one month: the month figures and the planned and tracked time per project.
 *
 * @property UtilizationMemberDetailDto $resource
 */
class UtilizationMemberResource extends BaseResource
{
    public function __construct(UtilizationMemberDetailDto $resource)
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
        $projects = [];
        foreach ($this->resource->projects as $project) {
            $projects[] = [
                'project_id' => $project->projectId,
                'name' => $project->name,
                'color' => $project->color,
                'client_name' => $project->clientName,
                'is_internal' => $project->isInternal,
                'is_billable' => $project->isBillable,
                /** Firm planned time in the month */
                'planned_firm_seconds' => $project->plannedFirmSeconds,
                /** Tentative planned time in the month */
                'planned_tentative_seconds' => $project->plannedTentativeSeconds,
                /** Tracked billable time that is not internal */
                'actual_billable_seconds' => $project->actualBillableSeconds,
                /** Tracked non-billable time that is not internal */
                'actual_non_billable_seconds' => $project->actualNonBillableSeconds,
                /** Tracked time on an internal project or task */
                'actual_internal_seconds' => $project->actualInternalSeconds,
                /** Whether the person has a plan line on the project */
                'on_plan' => $project->onPlan,
            ];
        }

        return [
            /** Month (Y-m) */
            'month' => $this->resource->month,
            /** Month of today (Y-m) */
            'current_month' => $this->resource->currentMonth,
            /** The person, with the plan accuracy over the completed weeks of the month */
            'person' => new UtilizationPersonResource($this->resource->person, false),
            /** Figures of the month */
            'figures' => new UtilizationMonthResource($this->resource->figures),
            /** Projects with planned or tracked time in the month, most time (actual + planned) first */
            'projects' => $projects,
            /** Tracked time without a project in the month (counts as internal) */
            'no_project_seconds' => $this->resource->noProjectSeconds,
        ];
    }
}
