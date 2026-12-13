<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

use App\Models\Member;
use App\Models\Project;
use App\Models\Task;

/**
 * Suggests the project and task for calendar events and learns from what the member logged them to.
 *
 * The default implementation (HistoryCalendarEventMatcher) only looks at the member's own past choices and calls no
 * external service. Another matcher (for example one backed by a language model) can be bound to this interface in
 * the AppServiceProvider; it must only suggest projects in $usableProjectIds.
 */
interface CalendarEventMatcher
{
    /**
     * @param  array<int|string, CalendarEventSignature>  $events
     * @param  callable(list<string>): list<string>  $usableProjectIds  Filters project IDs down to the ones the member can track time to
     * @return array<int|string, CalendarEventMatch|null> Same keys as $events
     */
    public function match(Member $member, array $events, callable $usableProjectIds): array;

    /**
     * Record that the member logged an event with this signature to the project and task.
     */
    public function remember(Member $member, CalendarEventSignature $event, Project $project, ?Task $task): void;
}
