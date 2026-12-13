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
                /** @var string $project_id ID of the project */
                'project_id' => $row['project_id'],
                /** @var string $name Name of the project */
                'name' => $row['name'],
                /** @var string $color Color of the project */
                'color' => $row['color'],
                /** @var string|null $client_id ID of the client, null without a client */
                'client_id' => $row['client_id'],
                /** @var string|null $client_name Name of the client, null without a client */
                'client_name' => $row['client_name'],
                /** @var bool $is_archived Whether the project is archived */
                'is_archived' => $row['is_archived'],
                /** @var bool $is_billable Whether the project is billable */
                'is_billable' => $row['is_billable'],
                /** @var 'none'|'estimate'|'approved' $plan_status Plan status of the project (none, estimate, approved) */
                'plan_status' => $row['plan_status'],
                /** @var 'baseline'|'version'|'live' $plan_source Plan that was compared: baseline (version 0), version (a change after approval) or live (no saved version) */
                'plan_source' => $row['plan_source'],
                /** @var int|null $version_number Number of the compared version, null for the live plan */
                'version_number' => $row['version_number'],
                /** @var string|null $starts_on Start of the project window (Y-m-d) */
                'starts_on' => $row['starts_on'],
                /** @var string|null $ends_on End of the project window (Y-m-d) */
                'ends_on' => $row['ends_on'],
                ...$this->figures($row['figures']),
            ];
        }

        $clients = [];
        foreach ($report->clients as $row) {
            $clients[] = [
                /** @var string|null $client_id ID of the client, null for projects without a client */
                'client_id' => $row['client_id'],
                /** @var string|null $client_name Name of the client, null for projects without a client */
                'client_name' => $row['client_name'],
                /** @var int $project_count Number of projects of the client in the report */
                'project_count' => $row['project_count'],
                /** @var int $flagged_project_count Number of flagged projects of the client */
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
            /** @var 'latest'|'baseline'|'live' $compare Requested compare target (latest, baseline, live) */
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
            /** @var int $planned_total_seconds Planned seconds of the whole compared plan */
            'planned_total_seconds' => $figures['planned_total_seconds'],
            /** @var int $planned_seconds Planned seconds in the window */
            'planned_seconds' => $figures['planned_seconds'],
            /** @var int $actual_seconds Tracked seconds in the window */
            'actual_seconds' => $figures['actual_seconds'],
            /** @var int $variance_seconds Actual minus planned seconds in the window */
            'variance_seconds' => $figures['variance_seconds'],
            /** @var float|null $variance_percent (actual − planned) ÷ planned in percent (one decimal), null if nothing was planned */
            'variance_percent' => $figures['variance_percent'],
            /** @var 'over'|'under'|'on_track'|'unplanned'|'no_activity' $status over, under, on_track (within ±threshold), unplanned (time without plan) or no_activity */
            'status' => $figures['status'],
            /** @var bool $flagged Whether the status is over, under or unplanned */
            'flagged' => $figures['flagged'],
            /** @var array{planned_billable: int, actual_billable: int, variance_billable: int, planned_cost: int, actual_cost: int, variance_cost: int, planned_margin: int, actual_margin: int} $money Money in cents (planned and actual billable amounts and costs, their variances and margins), only with resourcing:view-costs */
            'money' => $this->when($this->showCosts && $figures['money'] !== null, $figures['money']),
        ];

        return $data;
    }
}
