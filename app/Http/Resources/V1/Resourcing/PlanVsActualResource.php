<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Resourcing\PlanVsActualReportDto;
use App\Service\Resourcing\PlanVsActualService;
use Illuminate\Http\Request;

/**
 * A8: plan vs actual report. Durations are seconds, money is cents.
 *
 * @phpstan-import-type Figures from PlanVsActualService
 *
 * @property PlanVsActualReportDto $resource
 */
class PlanVsActualResource extends BaseResource
{
    public function __construct(PlanVsActualReportDto $resource, private readonly bool $showCosts)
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
        $report = $this->resource;

        $projects = [];
        foreach ($report->projects as $row) {
            $projects[] = [
                /** ID of the project */
                'project_id' => $row['project_id'],
                /** Name of the project */
                'name' => $row['name'],
                /** Color of the project */
                'color' => $row['color'],
                /** ID of the client, null without a client */
                'client_id' => $row['client_id'],
                /** Name of the client, null without a client */
                'client_name' => $row['client_name'],
                /** Whether the project is archived */
                'is_archived' => $row['is_archived'],
                /** Whether the project is billable */
                'is_billable' => $row['is_billable'],
                /** Plan status of the project (none, estimate, approved) */
                'plan_status' => $row['plan_status'],
                /** Plan that was compared: baseline (version 0), version (a change after approval) or live (no saved version) */
                'plan_source' => $row['plan_source'],
                /** Number of the compared version, null for the live plan */
                'version_number' => $row['version_number'],
                /** Start of the project window (Y-m-d) */
                'starts_on' => $row['starts_on'],
                /** End of the project window (Y-m-d) */
                'ends_on' => $row['ends_on'],
                ...$this->figures($row['figures']),
            ];
        }

        $clients = [];
        foreach ($report->clients as $row) {
            $clients[] = [
                /** ID of the client, null for projects without a client */
                'client_id' => $row['client_id'],
                /** Name of the client, null for projects without a client */
                'client_name' => $row['client_name'],
                /** Number of projects of the client in the report */
                'project_count' => $row['project_count'],
                /** Number of flagged projects of the client */
                'flagged_project_count' => $row['flagged_project_count'],
                ...$this->figures($row['figures']),
            ];
        }

        return [
            /** Monday of the first week of the window (Y-m-d), null: no lower limit */
            'from' => $report->from,
            /** Monday of the last week of the window (Y-m-d) */
            'to' => $report->to,
            /** Monday of the current week (Y-m-d) */
            'current_week' => $report->currentWeek,
            /** Tolerance in percent: a variance outside ±threshold is flagged (organization setting) */
            'threshold' => $report->threshold,
            /** Requested compare target (latest, baseline, live) */
            'compare' => $report->compare->value,
            /** Per project, sorted by client name (no client last), then project name */
            'projects' => $projects,
            /** Per client, sorted by client name, projects without a client last */
            'clients' => $clients,
            /** Totals over all projects of the report */
            'totals' => $this->figures($report->totals),
        ];
    }

    /**
     * @param  Figures  $figures
     * @return array<string, mixed>
     */
    private function figures(array $figures): array
    {
        $data = [
            /** Planned seconds of the whole compared plan */
            'planned_total_seconds' => $figures['planned_total_seconds'],
            /** Planned seconds in the window */
            'planned_seconds' => $figures['planned_seconds'],
            /** Tracked seconds in the window */
            'actual_seconds' => $figures['actual_seconds'],
            /** Actual minus planned seconds in the window */
            'variance_seconds' => $figures['variance_seconds'],
            /** (actual − planned) ÷ planned in percent (one decimal), null if nothing was planned */
            'variance_percent' => $figures['variance_percent'],
            /** over, under, on_track (within ±threshold), unplanned (time without plan) or no_activity */
            'status' => $figures['status'],
            /** Whether the status is over, under or unplanned */
            'flagged' => $figures['flagged'],
        ];
        if ($this->showCosts && $figures['money'] !== null) {
            /** Money in cents (planned and actual billable amounts and costs, their variances and margins), only with resourcing:view-costs */
            $data['money'] = $figures['money'];
        }

        return $data;
    }
}
