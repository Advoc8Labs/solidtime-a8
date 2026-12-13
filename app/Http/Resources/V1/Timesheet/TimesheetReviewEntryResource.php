<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Timesheet;

use App\Http\Resources\V1\BaseResource;
use App\Models\TimeEntry;
use Illuminate\Http\Request;

/**
 * A time entry as an approver sees it while reviewing a timesheet. Contains no money.
 *
 * @property TimeEntry $resource
 */
class TimesheetReviewEntryResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the time entry */
            'id' => $this->resource->id,
            /** Start (UTC) */
            'start' => $this->formatDateTime($this->resource->start),
            /** @var string|null $end End (UTC), null while running */
            'end' => $this->formatDateTime($this->resource->end),
            /** Duration in seconds, null while running */
            'duration' => $this->resource->end !== null ? (int) $this->resource->start->diffInSeconds($this->resource->end) : null,
            /** @var string|null $description Description */
            'description' => $this->resource->description,
            /** Type: work or break */
            'type' => $this->resource->type->value,
            /** Whether the entry is billable */
            'billable' => $this->resource->billable,
            /** ID of the project */
            'project_id' => $this->resource->project_id,
            /** Name of the project */
            'project_name' => $this->resource->project?->name,
            /** Color of the project */
            'project_color' => $this->resource->project?->color,
            /** Name of the task */
            'task_name' => $this->resource->task?->name,
        ];
    }
}
