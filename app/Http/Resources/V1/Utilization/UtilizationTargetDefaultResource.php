<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use App\Http\Resources\V1\BaseResource;
use App\Models\UtilizationTargetDefault;
use Illuminate\Http\Request;

/**
 * @property UtilizationTargetDefault $resource
 */
class UtilizationTargetDefaultResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|int|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the utilization target default */
            'id' => $this->resource->id,
            /** What the default applies to (job_title, department, employment_type) */
            'kind' => $this->resource->kind->value,
            /** Job title, department or employment type value, matched case-insensitively */
            'value' => $this->resource->value,
            /** Billable utilization target in percent of available capacity */
            'target' => $this->resource->target,
            /** Date when the default was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** Date when the default was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}
