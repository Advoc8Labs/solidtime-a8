<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Timesheet;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Timesheet\MyTimesheetDto;
use Illuminate\Http\Request;

/**
 * Timesheet days of the current member and who approves them
 *
 * @property MyTimesheetDto $resource
 */
class MyTimesheetResource extends BaseResource
{
    public function __construct(MyTimesheetDto $resource)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID of the member who approves the timesheet, null when nobody is set */
            'approver_member_id' => $this->resource->approverMemberId,
            /** Name of the member who approves the timesheet */
            'approver_name' => $this->resource->approverName,
            /** Submitted, approved and returned days in the range. Days that are not in the list are drafts. */
            'days' => TimesheetDayResource::collection($this->resource->days),
        ];
    }
}
