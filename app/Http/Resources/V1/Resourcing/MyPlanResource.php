<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Resourcing\MyPlanDto;
use Illuminate\Http\Request;

/**
 * The plan of the current member for one week and the weeks coming up. Never contains money.
 *
 * @property MyPlanDto $resource
 */
class MyPlanResource extends BaseResource
{
    public function __construct(MyPlanDto $resource)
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
        $lines = [];
        foreach ($this->resource->lines as $line) {
            $lines[] = [
                /** @var string $allocation_id ID of the plan line */
                'allocation_id' => $line->allocationId,
                /** @var string $project_id ID of the project */
                'project_id' => $line->projectId,
                /** @var string $project_name Name of the project */
                'project_name' => $line->projectName,
                /** @var string $project_color Color of the project */
                'project_color' => $line->projectColor,
                /** @var string|null $client_name Name of the client of the project */
                'client_name' => $line->clientName,
                /** @var int $planned_seconds Planned seconds in the week */
                'planned_seconds' => $line->plannedSeconds,
                /** @var int $logged_seconds Tracked seconds on the project in the week */
                'logged_seconds' => $line->loggedSeconds,
                /** @var int $left_seconds Planned seconds that are not tracked yet (never negative) */
                'left_seconds' => $line->leftSeconds(),
                /** @var bool $is_tentative Whether the line counts as tentative: marked as tentative, or the plan of the project is an estimate */
                'is_tentative' => $line->isTentative,
            ];
        }

        $comingUp = [];
        foreach ($this->resource->comingUp as $week) {
            $comingUp[] = [
                /** @var string $week_start Monday of the week (Y-m-d) */
                'week_start' => $week->weekStart,
                /** @var int $planned_seconds Planned seconds over all lines, tentative ones included */
                'planned_seconds' => $week->plannedSeconds,
                /** @var int $capacity_seconds Capacity in the week */
                'capacity_seconds' => $week->capacitySeconds,
            ];
        }

        return [
            /** @var string $week_start Monday of the week (Y-m-d) */
            'week_start' => $this->resource->weekStart,
            /** @var int $capacity_seconds Capacity of the member in the week */
            'capacity_seconds' => $this->resource->capacitySeconds,
            /** Plan lines of the member with planned time in the week, most time left first */
            'lines' => $lines,
            /** @var int $unplanned_logged_seconds Tracked seconds in the week on projects without a line in the week, or without a project */
            'unplanned_logged_seconds' => $this->resource->unplannedLoggedSeconds,
            /** The next weeks: planned time over all lines and capacity */
            'coming_up' => $comingUp,
        ];
    }
}
