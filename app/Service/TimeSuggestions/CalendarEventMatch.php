<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

/**
 * The project and task the matcher suggests for a calendar event.
 */
final readonly class CalendarEventMatch
{
    public const string BY_TITLE = 'title';

    public const string BY_ATTENDEES = 'attendees';

    /**
     * @param  string  $matchedBy  BY_TITLE or BY_ATTENDEES
     * @param  float  $confidence  0 to 1
     */
    public function __construct(
        public string $projectId,
        public ?string $taskId,
        public string $matchedBy,
        public float $confidence,
    ) {}
}
