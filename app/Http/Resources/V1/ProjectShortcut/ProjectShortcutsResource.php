<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\ProjectShortcut;

use App\Http\Resources\V1\BaseResource;
use Illuminate\Http\Request;

/**
 * Shortcuts at the top of the project picker of the current member.
 *
 * @property array{pinned: array<int, string>, recent: array<int, string>} $resource
 */
class ProjectShortcutsResource extends BaseResource
{
    /**
     * @param  array{pinned: array<int, string>, recent: array<int, string>}  $resource
     */
    public function __construct(array $resource)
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
            /** @var array<string> $pinned_project_ids IDs of the pinned projects, in the order they were pinned */
            'pinned_project_ids' => $this->resource['pinned'],
            /** @var array<string> $recent_project_ids IDs of the projects tracked in the last 30 days, the most recent first (at most 5) */
            'recent_project_ids' => $this->resource['recent'],
        ];
    }
}
