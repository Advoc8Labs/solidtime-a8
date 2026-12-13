<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\Project;
use App\Service\Dto\Resourcing\PlanTrackingDto;
use App\Service\Resourcing\PlanVariance;
use Illuminate\Http\Request;

/**
 * Tracking of a project's plan: KPIs, status sentence, "Needs attention" list, weekly series and per-person rows.
 * Money fields are only part of the response for members with the resourcing:view-costs permission.
 *
 * @property Project $resource
 */
class PlanTrackingResource extends BaseResource
{
    public function __construct(
        Project $resource,
        private readonly PlanTrackingDto $tracking,
        private readonly bool $showCosts,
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
        $tracking = $this->tracking;
        $threshold = $this->resource->organization->plan_variance_threshold;
        $varianceStatus = PlanVariance::status($tracking->kpis['plan_to_date_seconds'], $tracking->kpis['actual_to_date_seconds'], $threshold);

        $version = null;
        if ($tracking->version !== null) {
            $version = [
                /** ID of the compared plan version */
                'id' => $tracking->version->id,
                /** Number of the version, 0 is the baseline */
                'number' => $tracking->version->number,
                /** Kind of the version (baseline, change) */
                'kind' => $tracking->version->kind->value,
                /** Reason of the change */
                'reason' => $tracking->version->reason,
                /** Client sign-off of the version */
                'client_signoff' => $tracking->version->client_signoff->value,
                /** Date when the version was saved */
                'created_at' => $this->formatDateTime($tracking->version->created_at),
            ];
        }

        $attention = [];
        foreach ($tracking->attention as $item) {
            $attention[] = [
                /** Kind of problem (over_capacity, unplanned_time, under_burn, past_end, unassigned_role, leave_conflict) */
                'type' => $item['type'],
                /** Live plan line the item is about, null for time without a line */
                'allocation_id' => $item['allocation_id'],
                /** Member the item is about, null for a role line */
                'member_id' => $item['member_id'],
                /** Name of the member */
                'member_name' => $item['member_name'],
                /** Role of the line */
                'role_label' => $item['role_label'],
                /** Weeks involved (mondays, Y-m-d) */
                'weeks' => $item['weeks'],
                /** Short description of the problem */
                'detail' => $item['detail'],
                /** Suggested fix: an action and its parameters (see the decisions of R8 in BUILD_PLAN §11) */
                'fix' => [
                    'action' => $item['fix']['action'],
                    'params' => $item['fix']['params'],
                ],
            ];
        }

        $people = [];
        foreach ($tracking->people as $person) {
            $row = [
                /** Live plan line of the person, null if there is none */
                'allocation_id' => $person['allocation_id'],
                /** Member of the row, null for a role line */
                'member_id' => $person['member_id'],
                /** Name of the member, or the role of a role line */
                'name' => $person['name'],
                /** Role of a role line */
                'role_label' => $person['role_label'],
                /** Planned seconds of the compared plan */
                'planned_total' => $person['planned_total'],
                /** Planned seconds up to and including the current week */
                'planned_to_date' => $person['planned_to_date'],
                /** Actual seconds up to and including the current week */
                'actual_to_date' => $person['actual_to_date'],
                /** Actual to date minus planned to date (positive: more time than planned) */
                'variance' => $person['variance'],
                /** not_started, over_budget, behind, ahead, on_track, or unplanned (time without a line) */
                'status' => $person['status'],
            ];
            if ($this->showCosts && $person['money'] !== null) {
                /** Billable amount of the planned total in cents */
                $row['planned_billable'] = $person['money']['planned_billable'];
                /** Billable amount of the actual time to date in cents */
                $row['actual_billable'] = $person['money']['actual_billable'];
                /** Cost of the planned total in cents */
                $row['planned_cost'] = $person['money']['planned_cost'];
                /** Cost of the actual time to date in cents */
                $row['actual_cost'] = $person['money']['actual_cost'];
                /** A8: billable amount of the planned time to date in cents */
                $row['planned_billable_to_date'] = $person['money']['planned_billable_to_date'];
                /** A8: cost of the planned time to date in cents */
                $row['planned_cost_to_date'] = $person['money']['planned_cost_to_date'];
            }
            $people[] = $row;
        }

        $data = [
            /** Plan fields of the project */
            'project' => (new PlanProjectResource($this->resource))->toArray($request),
            /** Requested compare target */
            'compare' => $tracking->compare->value,
            /** Compare target that was used: live if the requested version does not exist yet */
            'compared_to' => $tracking->comparedTo->value,
            /** Compared plan version, null for the live plan */
            'version' => $version,
            /** Whether the project has an approved baseline (then every week has baseline_seconds) */
            'has_baseline' => $tracking->hasBaseline,
            /** Monday of the current week (Y-m-d) */
            'current_week' => $tracking->currentWeek,
            /** Status of the project (not_started, over_budget, behind, ahead, on_track) */
            'status' => $tracking->status->value,
            /** Status sentence, with "· N things need attention" when the attention list is not empty */
            'sentence' => $tracking->sentence,
            /** Key figures in seconds */
            'kpis' => $tracking->kpis,
            /** A8: actual to date against planned to date, flagged outside ±threshold % (organization setting) */
            'variance' => [
                /** (actual to date − planned to date) ÷ planned to date in percent (one decimal), null if nothing is planned to date */
                'percent' => PlanVariance::percent($tracking->kpis['plan_to_date_seconds'], $tracking->kpis['actual_to_date_seconds']),
                /** Tolerance in percent */
                'threshold' => $threshold,
                /** over, under, on_track, unplanned or no_activity */
                'status' => $varianceStatus,
                /** Whether the status is over, under or unplanned */
                'flagged' => PlanVariance::isFlagged($varianceStatus),
            ],
            /** Needs attention, worked out from the live plan */
            'attention' => $attention,
            /** Planned (compared plan), actual and baseline seconds per week */
            'weeks' => $tracking->weeks,
            /** Per person (and role line) of the compared plan, plus people who logged time without a line */
            'people' => $people,
        ];

        if ($this->showCosts && $tracking->money !== null) {
            /** Money of the project in cents: billable and cost of the planned total and of the actual time to date */
            $data['money'] = $tracking->money;
        }

        return $data;
    }
}
