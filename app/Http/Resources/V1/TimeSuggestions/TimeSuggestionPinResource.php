<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\TimeSuggestions;

use App\Http\Resources\V1\BaseResource;
use App\Models\TimeSuggestionPin;
use Illuminate\Http\Request;

/**
 * @property TimeSuggestionPin $resource
 */
class TimeSuggestionPinResource extends BaseResource
{
    /**
     * @return array<string, string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string $id ID of the pin */
            'id' => $this->resource->id,
            /** @var string $project_id ID of the project */
            'project_id' => $this->resource->project_id,
            /** @var string|null $task_id ID of the task, null when the project is pinned without a task */
            'task_id' => $this->resource->task_id,
        ];
    }
}
