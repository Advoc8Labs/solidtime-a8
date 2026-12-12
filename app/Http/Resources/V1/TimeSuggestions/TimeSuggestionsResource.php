<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\TimeSuggestions;

use App\Http\Resources\V1\BaseResource;
use App\Service\TimeSuggestions\TimeSuggestion;
use App\Service\TimeSuggestions\TimeSuggestions;
use Illuminate\Http\Request;

/**
 * Suggestions panel of the current member: pinned, scheduled and recent project + task combinations.
 *
 * @property TimeSuggestions $resource
 */
class TimeSuggestionsResource extends BaseResource
{
    public function __construct(TimeSuggestions $resource)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string $week_start Monday of the week of the scheduled suggestions (Y-m-d) */
            'week_start' => $this->resource->weekStart,
            /** @var array<int, array{project_id: string, project_name: string, project_color: string, client_id: string|null, client_name: string|null, task_id: string|null, task_name: string|null, pin_id: string|null, role_label: string|null, planned_seconds: int|null, last_tracked_at: string|null}> $pinned Pinned combinations, oldest pin first */
            'pinned' => array_map(fn (TimeSuggestion $suggestion): array => $this->item($suggestion), $this->resource->pinned),
            /** @var array<int, array{project_id: string, project_name: string, project_color: string, client_id: string|null, client_name: string|null, task_id: string|null, task_name: string|null, pin_id: string|null, role_label: string|null, planned_seconds: int|null, last_tracked_at: string|null}> $scheduled Plan lines of the member with planned time in the week, most planned time first. Without pinned combinations. */
            'scheduled' => array_map(fn (TimeSuggestion $suggestion): array => $this->item($suggestion), $this->resource->scheduled),
            /** @var array<int, array{project_id: string, project_name: string, project_color: string, client_id: string|null, client_name: string|null, task_id: string|null, task_name: string|null, pin_id: string|null, role_label: string|null, planned_seconds: int|null, last_tracked_at: string|null}> $recent Combinations tracked in the last 30 days, most recent first. Without pinned combinations. */
            'recent' => array_map(fn (TimeSuggestion $suggestion): array => $this->item($suggestion), $this->resource->recent),
        ];
    }

    /**
     * @return array{project_id: string, project_name: string, project_color: string, client_id: string|null, client_name: string|null, task_id: string|null, task_name: string|null, pin_id: string|null, role_label: string|null, planned_seconds: int|null, last_tracked_at: string|null}
     */
    private function item(TimeSuggestion $suggestion): array
    {
        return [
            'project_id' => $suggestion->projectId,
            'project_name' => $suggestion->projectName,
            'project_color' => $suggestion->projectColor,
            // The client always follows the project
            'client_id' => $suggestion->clientId,
            'client_name' => $suggestion->clientName,
            'task_id' => $suggestion->taskId,
            'task_name' => $suggestion->taskName,
            // Only for pinned suggestions
            'pin_id' => $suggestion->pinId,
            // Only for scheduled suggestions
            'role_label' => $suggestion->roleLabel,
            'planned_seconds' => $suggestion->plannedSeconds,
            // Only for recent suggestions (Format: "Y-m-d\TH:i:s\Z")
            'last_tracked_at' => $suggestion->lastTrackedAt,
        ];
    }
}
