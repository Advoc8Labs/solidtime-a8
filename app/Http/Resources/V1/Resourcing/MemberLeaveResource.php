<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\MemberLeave;
use Illuminate\Http\Request;

/**
 * @property MemberLeave $resource
 */
class MemberLeaveResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the leave */
            'id' => $this->resource->id,
            /** ID of the member the leave is for */
            'member_id' => $this->resource->member_id,
            /** First day of the leave (format: Y-m-d), included */
            'starts_on' => $this->resource->starts_on->format('Y-m-d'),
            /** Last day of the leave (format: Y-m-d), included */
            'ends_on' => $this->resource->ends_on->format('Y-m-d'),
            /** Kind of the leave (holiday, sick, other) */
            'kind' => $this->resource->kind->value,
            /** Optional note */
            'note' => $this->resource->note,
            /** Date when the leave was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** Date when the leave was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}
