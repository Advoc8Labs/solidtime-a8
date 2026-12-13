<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

/**
 * One project (+ task) suggestion of the time suggestions panel. The client always comes from the project.
 */
final readonly class TimeSuggestion
{
    public function __construct(
        public string $projectId,
        public string $projectName,
        public string $projectColor,
        public ?string $clientId,
        public ?string $clientName,
        public ?string $taskId,
        public ?string $taskName,
        public ?string $pinId = null,
        public ?string $roleLabel = null,
        public ?int $plannedSeconds = null,
        public ?string $lastTrackedAt = null,
    ) {}

    public function key(): string
    {
        return $this->projectId.'|'.($this->taskId ?? '');
    }
}
