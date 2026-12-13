<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

/**
 * Matcher results for a batch of calendar events, keyed by event key (null when nothing matched).
 */
final readonly class CalendarEventMatches
{
    /**
     * @param  array<int|string, CalendarEventMatch|null>  $matches
     */
    public function __construct(
        public array $matches,
    ) {}
}
