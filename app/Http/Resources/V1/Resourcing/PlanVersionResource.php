<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\PlanVersion;
use Illuminate\Http\Request;

/**
 * Summary of a saved plan version, without its snapshot.
 * Money fields are only part of the response for members with the resourcing:view-costs permission.
 *
 * @property PlanVersion $resource
 */
class PlanVersionResource extends BaseResource
{
    public function __construct(
        PlanVersion $resource,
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
        $data = [
            /** ID of the version */
            'id' => $this->resource->id,
            /** 0 for the approved baseline, 1, 2, ... for changes */
            'number' => $this->resource->number,
            /** baseline or change */
            'kind' => $this->resource->kind->value,
            /** Why the plan changed, null for the baseline */
            'reason' => $this->resource->reason,
            /** Whether the client signed off: not_needed, pending or approved */
            'client_signoff' => $this->resource->client_signoff->value,
            /** Planned seconds of all lines of the version */
            'total_seconds' => $this->resource->total_seconds,
        ];
        if ($this->showCosts) {
            /** Billable amount of the version in cents, null if no line has a billable rate */
            $data['total_billable'] = $this->resource->total_billable;
            /** Cost of the version in cents, null if no line has a cost rate */
            $data['total_cost'] = $this->resource->total_cost;
        }
        /** ID of the member who saved the version, null if they were removed */
        $data['created_by_member_id'] = $this->resource->created_by_member_id;
        /** Name of the member who saved the version, null if they were removed */
        $data['created_by_name'] = $this->resource->createdBy?->user->name;
        /** Date when the version was saved */
        $data['created_at'] = $this->formatDateTime($this->resource->created_at);

        return $data;
    }
}
