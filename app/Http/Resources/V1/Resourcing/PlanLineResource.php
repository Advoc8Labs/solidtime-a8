<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Http\Resources\V1\BaseResource;
use App\Models\AllocationWeek;
use App\Models\ProjectAllocation;
use Illuminate\Http\Request;

/**
 * A line of a project plan with all its planned weeks.
 * Money fields are only part of the response for members with the resourcing:view-costs permission.
 *
 * @property ProjectAllocation $resource
 */
class PlanLineResource extends BaseResource
{
    public function __construct(
        ProjectAllocation $resource,
        private readonly bool $showCosts,
        private readonly ?int $billRate,
    ) {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|int|null|array<int, array<string, string|int|null>>>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource->member;
        $totalSeconds = 0;
        $weeks = [];
        foreach ($this->resource->weeks as $week) {
            /** @var AllocationWeek $week */
            $totalSeconds += $week->seconds;
            $weeks[] = [
                /** Monday of the week (Y-m-d) */
                'week_start' => $this->formatDate($week->week_start),
                /** Planned seconds in the week */
                'seconds' => $week->seconds,
            ];
        }

        $data = [
            /** ID of the plan line */
            'id' => $this->resource->id,
            /** ID of the project */
            'project_id' => $this->resource->project_id,
            /** ID of the member, null for a role-only line */
            'member_id' => $this->resource->member_id,
            /** Name of the member, null for a role-only line */
            'member_name' => $member?->user->name,
            /** Whether the member is a placeholder (not a real user yet) */
            'member_is_placeholder' => $member !== null ? $member->user->is_placeholder : null,
            /** Job title of the member */
            'member_job_title' => $member?->job_title,
            /** Role of the line, required for role-only lines */
            'role_label' => $this->resource->role_label,
            /** Whether the line is marked as tentative */
            'is_tentative' => $this->resource->is_tentative,
            /** Whether the line counts as tentative: marked as tentative, or the plan of the project is an estimate */
            'counts_as_tentative' => $this->resource->is_tentative || $this->resource->project->plan_status === PlanStatus::Estimate,
            /** Free text note */
            'note' => $this->resource->note,
            /** Position of the line in the plan */
            'sort_order' => $this->resource->sort_order,
            /** Sum of the planned seconds of all weeks */
            'total_seconds' => $totalSeconds,
            /** Weeks with planned time, sorted by week. Weeks without planned time are not listed. */
            'weeks' => $weeks,
        ];

        if ($this->showCosts) {
            $costRate = $member?->cost_rate;
            /** Billable rate in cents per hour (project member, project, member, organization), null if the project is not billable */
            $data['bill_rate'] = $this->billRate;
            /** Cost rate of the member in cents per hour */
            $data['cost_rate'] = $costRate;
            /** Billable amount of the planned time in cents */
            $data['total_billable'] = $this->billRate === null ? null : (int) round($totalSeconds * $this->billRate / 3600);
            /** Cost of the planned time in cents */
            $data['total_cost'] = $costRate === null ? null : (int) round($totalSeconds * $costRate / 3600);
        }

        /** Date when the line was created */
        $data['created_at'] = $this->formatDateTime($this->resource->created_at);
        /** Date when the line was last updated */
        $data['updated_at'] = $this->formatDateTime($this->resource->updated_at);

        return $data;
    }
}
