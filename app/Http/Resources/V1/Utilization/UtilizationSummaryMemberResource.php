<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Models\Member;
use App\Service\Utilization\UtilizationSummaryService;
use Illuminate\Http\Request;

/**
 * A8: hours by project of one person for one month or quarter. Durations are seconds.
 *
 * @phpstan-import-type SummaryProject from UtilizationSummaryService
 *
 * @property Member $resource
 */
class UtilizationSummaryMemberResource extends BaseResource
{
    /**
     * @param  list<SummaryProject>  $projects
     */
    public function __construct(
        Member $resource,
        private readonly string $period,
        private readonly string $periodType,
        private readonly array $projects,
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
        $projects = [];
        foreach ($this->projects as $project) {
            $projects[] = [
                /** ID of the project, null for time without a project */
                'project_id' => $project['project_id'],
                /** Name of the project ("No project" for time without a project) */
                'name' => $project['name'],
                /** Color of the project */
                'color' => $project['color'],
                /** Name of the client */
                'client_name' => $project['client_name'],
                /** Whether the project is internal */
                'is_internal' => $project['is_internal'],
                /** Whether the project is billable */
                'is_billable' => $project['is_billable'],
                /** Firm planned time in the period */
                'planned_seconds' => $project['planned_seconds'],
                /** Tracked billable time that is not internal */
                'billable_seconds' => $project['billable_seconds'],
                /** Tracked non-billable time that is not internal */
                'non_billable_seconds' => $project['non_billable_seconds'],
                /** Tracked internal time */
                'internal_seconds' => $project['internal_seconds'],
            ];
        }

        return [
            /** ID of the member */
            'member_id' => $this->resource->getKey(),
            /** Period: a month (Y-m) or a quarter (Y-Qn) */
            'period' => $this->period,
            /** month or quarter */
            'period_type' => $this->periodType,
            /** Projects with planned or tracked time in the period, most tracked time first */
            'projects' => $projects,
        ];
    }
}
