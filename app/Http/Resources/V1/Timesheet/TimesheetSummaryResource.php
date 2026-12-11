<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Timesheet;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Timesheet\TimesheetSummaryDto;
use Illuminate\Http\Request;

/**
 * @property TimesheetSummaryDto $resource
 */
class TimesheetSummaryResource extends BaseResource
{
    public function __construct(TimesheetSummaryDto $resource)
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
            /** Name of the member who approves the current member's timesheet, null when nobody is set */
            'approver_name' => $this->resource->approverName,
            /** Whether the current member approves the timesheet of at least one person */
            'is_approver' => $this->resource->isApprover,
            /** Whether the current member can approve the timesheet of everybody in the organization */
            'can_approve_all' => $this->resource->canApproveAll,
            /** Days waiting for the current member's review */
            'pending_review_count' => $this->resource->pendingReviewCount,
        ];
    }
}
