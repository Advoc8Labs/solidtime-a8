<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\TimeSuggestions;

use App\Http\Resources\V1\BaseResource;
use App\Service\TimeSuggestions\CalendarEventMatch;
use Illuminate\Http\Request;

/**
 * @property array<int|string, CalendarEventMatch|null> $resource Keyed by event key
 */
class CalendarEventMatchCollection extends BaseResource
{
    /**
     * @param  array<int|string, CalendarEventMatch|null>  $resource
     */
    public function __construct(array $resource)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<int, array{key: string, project_id: string|null, task_id: string|null, matched_by: string|null, confidence: float|null}>
     */
    public function toArray(Request $request): array
    {
        $result = [];
        foreach ($this->resource as $key => $match) {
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
