<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\OrganizationHoliday;
use Illuminate\Http\Request;

/**
 * @property OrganizationHoliday $resource
 */
class HolidayResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the holiday */
            'id' => $this->resource->id,
            /** Date of the holiday (format: Y-m-d) */
            'date' => $this->resource->date->format('Y-m-d'),
            /** Name of the holiday */
            'name' => $this->resource->name,
            /** Date when the holiday was created */
            'created_at' => $this->formatDateTime($this->resource->created_at),
            /** Date when the holiday was last updated */
            'updated_at' => $this->formatDateTime($this->resource->updated_at),
        ];
    }
}
