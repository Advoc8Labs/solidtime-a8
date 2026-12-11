<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\ProjectShortcut;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\ProjectShortcutsDto;
use Illuminate\Http\Request;

/**
 * Shortcuts at the top of the project picker of the current member.
 *
 * @property ProjectShortcutsDto $resource
 */
class ProjectShortcutsResource extends BaseResource
{
    public function __construct(ProjectShortcutsDto $resource)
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
            /** IDs of the pinned projects, in the order they were pinned */
            'pinned_project_ids' => $this->resource->pinnedProjectIds,
            /** IDs of the projects tracked in the last 30 days, the most recent first (at most 5) */
            'recent_project_ids' => $this->resource->recentProjectIds,
        ];
    }
}
