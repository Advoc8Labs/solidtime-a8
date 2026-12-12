<?php

declare(strict_types=1);

namespace App\Service\TimeSuggestions;

use App\Models\CalendarEventMapping;
use App\Models\Member;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Matches calendar events to what the member most recently logged an event with a similar title, or with exactly
 * the same attendees, to. No language model and no external service.
 */
class HistoryCalendarEventMatcher implements CalendarEventMatcher
{
    /**
     * Share of title words two titles need in common to count as similar.
     */
    public const float TITLE_SIMILARITY_THRESHOLD = 0.5;

    /**
     * Number of most recently used mappings compared by title.
     */
    private const int RECENT_MAPPINGS = 500;

    public function match(Member $member, array $events, callable $usableProjectIds): array
    {
        $result = array_map(fn (): ?CalendarEventMatch => null, $events);
        $events = array_filter($events, fn (CalendarEventSignature $event): bool => ! $event->isEmpty());
        if (count($events) === 0) {
            return $result;
        }

        $mappings = $this->candidates($member, $events);
        if ($mappings->isEmpty()) {
            return $result;
        }
        /** @var list<string> $projectIds */
        $projectIds = $mappings->pluck('project_id')->unique()->values()->all();
        $usable = array_flip($usableProjectIds($projectIds));
        $doneTaskIds = array_flip(Task::query()
            ->whereIn('id', $mappings->pluck('task_id')->filter()->unique()->values()->all())
            ->whereNotNull('done_at')
            ->pluck('id')
            ->all());

        foreach ($events as $key => $event) {
            $best = null;
            $bestRank = null;
            foreach ($mappings as $mapping) {
                if (! isset($usable[$mapping->project_id])) {
                    continue;
                }
                $similarity = $event->titleSimilarity($mapping->title_tokens);
                $byTitle = $similarity >= self::TITLE_SIMILARITY_THRESHOLD;
                $byAttendees = $event->hasAttendees() && $mapping->attendees_hash === $event->attendeesHash;
                if (! $byTitle && ! $byAttendees) {
                    continue;
                }
                // Most recently used wins, then the closer match
                $confidence = max($byTitle ? $similarity : 0.0, $byAttendees ? 0.75 : 0.0, $byTitle && $byAttendees ? 1.0 : 0.0);
                $rank = [$mapping->last_used_at->getTimestamp(), $confidence, $mapping->use_count];
                if ($bestRank === null || $rank > $bestRank) {
                    $bestRank = $rank;
                    $taskId = $mapping->task_id !== null && ! isset($doneTaskIds[$mapping->task_id]) ? $mapping->task_id : null;
                    $best = new CalendarEventMatch(
                        $mapping->project_id,
                        $taskId,
                        $byTitle ? CalendarEventMatch::BY_TITLE : CalendarEventMatch::BY_ATTENDEES,
                        round($confidence, 2),
                    );
                }
            }
            $result[$key] = $best;
        }

        return $result;
    }

    public function remember(Member $member, CalendarEventSignature $event, Project $project, ?Task $task): void
    {
        if ($event->isEmpty()) {
            return;
        }
        $now = Carbon::now();
        CalendarEventMapping::query()->upsert([[
            'id' => (string) Str::uuid(),
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'project_id' => $project->getKey(),
            'task_id' => $task?->getKey(),
            'title_hash' => $event->titleHash(),
            'title_tokens' => json_encode($event->titleTokens, JSON_THROW_ON_ERROR),
            'attendees_hash' => $event->attendeesHash,
            'use_count' => 1,
            'last_used_at' => $now,
        ]], ['member_id', 'title_hash', 'attendees_hash'], [
            'project_id' => $project->getKey(),
            'task_id' => $task?->getKey(),
            'use_count' => DB::raw('calendar_event_mappings.use_count + 1'),
            'last_used_at' => $now,
        ]);
    }

    /**
     * The member's most recently used mappings, and all mappings with the attendees of one of the events.
     *
     * @param  array<int|string, CalendarEventSignature>  $events
     * @return Collection<int, CalendarEventMapping>
     */
    private function candidates(Member $member, array $events): Collection
    {
        $attendeeHashes = [];
        foreach ($events as $event) {
            if ($event->hasAttendees()) {
                $attendeeHashes[$event->attendeesHash] = true;
            }
        }
        $recent = CalendarEventMapping::query()
            ->whereBelongsTo($member, 'member')
            ->orderByDesc('last_used_at')
            ->limit(self::RECENT_MAPPINGS)
            ->get();
        if (count($attendeeHashes) === 0) {
            return $recent;
        }
        $byAttendees = CalendarEventMapping::query()
            ->whereBelongsTo($member, 'member')
            ->whereIn('attendees_hash', array_keys($attendeeHashes))
            ->whereNotIn('id', $recent->modelKeys())
            ->orderByDesc('last_used_at')
            ->limit(self::RECENT_MAPPINGS)
            ->get();

        return $recent->concat($byAttendees);
    }
}
