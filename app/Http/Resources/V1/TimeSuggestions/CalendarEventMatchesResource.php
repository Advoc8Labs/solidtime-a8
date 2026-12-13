<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\TimeSuggestions;

use App\Http\Resources\V1\BaseResource;
use App\Service\TimeSuggestions\CalendarEventMatches;
use Illuminate\Http\Request;

/**
 * Matcher results for calendar events, one item per requested event.
 *
 * @property CalendarEventMatches $resource
 */
class CalendarEventMatchesResource extends BaseResource
{
    public function __construct(CalendarEventMatches $resource)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<int, array{key: string, project_id: string|null, task_id: string|null, matched_by: string|null, confidence: float|null}>
     */
    public function toArray(Request $request): array
    {
        $result = [];
        foreach ($this->resource->matches as $key => $match) {
            $result[] = [
                'key' => (string) $key,
                // Null when nothing matched
                'project_id' => $match?->projectId,
                'task_id' => $match?->taskId,
                // "title" (a similar title) or "attendees" (the same attendees)
                'matched_by' => $match?->matchedBy,
                'confidence' => $match?->confidence,
            ];
        }

        return $result;
    }
}
