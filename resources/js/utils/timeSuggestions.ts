// A8 time suggestions: pure helpers shared by the suggestions panel, the calendar and the timesheet.

/** An unlogged Google Calendar event, as returned by the Google Calendar integration. */
export interface GoogleCalendarEvent {
    key: string;
    title: string;
    start: string;
    end: string;
    token: string;
    imported: boolean;
    // Opaque hashes of the title and attendees, to find a matching project (time suggestions)
    match_signature?: string;
}

export interface TimeSuggestionItem {
    project_id: string;
    project_name: string;
    project_color: string;
    client_id: string | null;
    client_name: string | null;
    task_id: string | null;
    task_name: string | null;
    pin_id: string | null;
    role_label: string | null;
    planned_seconds: number | null;
    last_tracked_at: string | null;
}

export interface TimeSuggestionLists {
    week_start: string;
    pinned: TimeSuggestionItem[];
    scheduled: TimeSuggestionItem[];
    recent: TimeSuggestionItem[];
}

export interface CalendarEventMatch {
    key: string;
    project_id: string | null;
    task_id: string | null;
    matched_by: 'title' | 'attendees' | null;
    confidence: number | null;
}

/** What picking a suggestion fills in. The client always follows the project. */
export interface PickedSuggestion {
    projectId: string;
    taskId: string | null;
}

export function suggestionKey(projectId: string, taskId: string | null): string {
    return `${projectId}|${taskId ?? ''}`;
}

/**
 * The server already leaves pinned combinations out of scheduled and recent. Do it again on the client so that a
 * pin made a moment ago takes effect before the list is refetched.
 */
export function withoutPinned(lists: TimeSuggestionLists): TimeSuggestionLists {
    const pinned = new Set(
        lists.pinned.map((item) => suggestionKey(item.project_id, item.task_id))
    );
    const notPinned = (item: TimeSuggestionItem) =>
        !pinned.has(suggestionKey(item.project_id, item.task_id));
    return {
        ...lists,
        scheduled: lists.scheduled.filter(notPinned),
        recent: lists.recent.filter(notPinned),
    };
}

export function suggestionNoteFor(match: CalendarEventMatch | undefined): string | undefined {
    if (!match?.project_id) return undefined;
    return match.matched_by === 'attendees'
        ? 'Preselected from the last meeting you logged with the same attendees.'
        : 'Preselected from the last meeting you logged with a similar title.';
}
