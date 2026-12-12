<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

final readonly class TimeSuggestions
{
    /**
     * @param  list<TimeSuggestion>  $pinned
     * @param  list<TimeSuggestion>  $scheduled
     * @param  list<TimeSuggestion>  $recent
     */
    public function __construct(
        public string $weekStart,
        public array $pinned,
        public array $scheduled,
        public array $recent,
    ) {}
}
