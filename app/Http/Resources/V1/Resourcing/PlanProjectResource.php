<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\Project;
use Illuminate\Http\Request;

/**
 * The plan fields of a project.
 *
 * @property Project $resource
 */
class PlanProjectResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the project */
            'id' => $this->resource->id,
            /** Name of the project */
            'name' => $this->resource->name,
            /** Whether the project is billable */
            'is_billable' => $this->resource->is_billable,
            /** First day of the plan window (Y-m-d) */
            'starts_on' => $this->formatDate($this->resource->starts_on),
            /** Last day of the plan window (Y-m-d) */
            'ends_on' => $this->formatDate($this->resource->ends_on),
            /** Stage of the plan (none, estimate, approved) */
            'plan_status' => $this->resource->plan_status->value,
            /** Date when the plan was approved */
            'approved_at' => $this->formatDateTime($this->resource->approved_at),
        ];
    }
}
