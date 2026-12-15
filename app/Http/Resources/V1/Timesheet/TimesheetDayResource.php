<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Timesheet;

use App\Http\Resources\V1\BaseResource;
use App\Models\TimesheetDay;
use Illuminate\Http\Request;

/**
 * @property TimesheetDay $resource
 */
class TimesheetDayResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|int|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the timesheet day */
            'id' => $this->resource->id,
            /** ID of the member the day belongs to */
            'member_id' => $this->resource->member_id,
            /** Name of the member the day belongs to */
            'member_name' => $this->resource->member->user->name,
            /** The day (format: Y-m-d) in the timezone of the member */
            'date' => $this->resource->date->format('Y-m-d'),
            /** Status: submitted, approved or returned */
            'status' => $this->resource->status->value,
            /** Tracked work time of the day in seconds, when it was last submitted */
            'tracked_seconds' => $this->resource->tracked_seconds,
            /** When the day was last submitted */
            'submitted_at' => $this->formatDateTime($this->resource->submitted_at),
            /** @var string|null $reviewed_at When the day was approved or returned */
            'reviewed_at' => $this->formatDateTime($this->resource->reviewed_at),
            /** Name of the member who approved or returned the day */
            'reviewed_by_name' => $this->resource->reviewedBy?->user->name,
            /** Comment of the approver when the day was returned */
            'comment' => $this->resource->comment,
            /** @var string|null $reopen_requested_at A8: when the member asked to reopen the approved day; null when there is no open request */
            'reopen_requested_at' => $this->formatDateTime($this->resource->reopen_requested_at),
            /** A8: the member's message with the open reopen request */
            'reopen_request_message' => $this->resource->reopen_request_message,
        ];
    }
}
