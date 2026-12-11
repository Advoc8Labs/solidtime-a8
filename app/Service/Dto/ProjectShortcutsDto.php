<?php

declare(strict_types=1);

namespace App\Service\Dto;

/**
 * Shortcuts at the top of the project picker of one member.
 */
readonly class ProjectShortcutsDto
{
    /**
     * @param  array<int, string>  $pinnedProjectIds  IDs of the pinned projects, in the order they were pinned
     * @param  array<int, string>  $recentProjectIds  IDs of the projects tracked lately, the most recent first
     */
    public function __construct(
        public array $pinnedProjectIds,
        public array $recentProjectIds,
    ) {}
}
