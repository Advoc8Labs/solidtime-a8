<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Member;

use App\Http\Resources\V1\BaseResource;
use App\Models\Member;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * @property Member $resource
 */
class MemberResource extends BaseResource
{
    private bool $showCostRate;

    /**
     * @param  bool  $showCostRate  Whether the viewer has the resourcing:view-costs permission, cost_rate is omitted otherwise
     */
    public function __construct(Member $resource, bool $showCostRate = false)
    {
        parent::__construct($resource);

        $this->showCostRate = $showCostRate;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|int|null|array<string>>
     */
    public function toArray(Request $request): array
    {
        $data = [
            /** ID of membership */
            'id' => $this->resource->id,
            /** ID of user */
            'user_id' => $this->resource->user->id,
            /** Name */
            'name' => $this->resource->user->name,
            /** Email */
            'email' => $this->resource->user->email,
            /** Role */
            'role' => $this->resource->role,
            /** Placeholder user for imports, user might not really exist and does not know about this placeholder membership */
            'is_placeholder' => $this->resource->user->is_placeholder,
            /** Billable rate in cents per hour */
            'billable_rate' => $this->resource->billable_rate,
            /** Employment type (fte, freelance, crew) */
            'employment_type' => $this->resource->employment_type->value,
            /** Job title */
            'job_title' => $this->resource->job_title,
            /** Department */
            'department' => $this->resource->department,
            /** Capacity in seconds per week, null means the organization default (40 hours) */
            'weekly_capacity' => $this->resource->weekly_capacity,
            /** @var array<string>|null $working_days Working days (monday ... sunday), null means monday to friday */
            'working_days' => $this->resource->working_days !== null ? array_values($this->resource->working_days) : null,
            /** First day the member is available (format: Y-m-d), null means no limit */
            'available_from' => $this->formatDate($this->resource->available_from),
            /** Last day the member is available (format: Y-m-d), null means no limit */
            'available_until' => $this->formatDate($this->resource->available_until),
            /** ID of the member who approves this member's timesheet, null for nobody */
            'timesheet_approver_member_id' => $this->resource->timesheet_approver_member_id,
            /** Billable utilization target in percent of available capacity, null means the organization defaults apply */
            'utilization_target' => $this->resource->utilization_target,
            /** Contract cap in seconds per contract_cap_period, null means no cap */
            'contract_cap_seconds' => $this->resource->contract_cap_seconds,
            /** Period of the contract cap (month, contract), null without a cap */
            'contract_cap_period' => $this->resource->contract_cap_period?->value,
        ];
        if ($this->showCostRate) {
            /** Cost rate in cents per hour, only included with the resourcing:view-costs permission */
            $data['cost_rate'] = $this->resource->cost_rate;
        }

        return $data;
    }
}
