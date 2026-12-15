/**
 * A8: pure helpers behind the Time page and Calendar actions (start/stop from a row, duplicate,
 * delete with undo, locked timesheet days). Kept free of stores and API calls so they can be unit tested.
 */
import type { TimeEntry } from '@/packages/api/src';

/**
 * Body of a create request without the member. Spelled out because Omit<CreateTimeEntryBody, ...>
 * drops the known keys of the passthrough schema type.
 */
export type TimeEntryBody = {
    start: string;
    end: string | null;
    billable: boolean;
    type?: 'work' | 'break';
    description?: string | null;
    project_id?: string | null;
    task_id?: string | null;
    tags?: string[] | null;
    notes?: string | null;
};

type EntryDetails = Pick<
    TimeEntry,
    'description' | 'project_id' | 'task_id' | 'billable' | 'tags' | 'type'
>;

/** What the play/stop button of a row does: a running row only stops, any other row starts a new timer. */
export function rowTimerAction(entry: Pick<TimeEntry, 'end'>): 'stop' | 'start' {
    return entry.end === null ? 'stop' : 'start';
}

/** Body of a new running timer with the details of an existing entry. */
export function startBodyFrom(entry: EntryDetails, start: string): TimeEntryBody {
    if (entry.type === 'break') {
        return { start, end: null, billable: false, type: 'break', description: entry.description };
    }
    return {
        start,
        end: null,
        billable: entry.billable,
        type: entry.type,
        description: entry.description,
        project_id: entry.project_id,
        task_id: entry.task_id,
        tags: [...entry.tags],
    };
}

/** Body that recreates a deleted (or duplicates an existing) entry with the same times and details. */
export function restoreBodyFrom(
    entry: EntryDetails & Pick<TimeEntry, 'start' | 'end'> & { notes?: string | null }
): TimeEntryBody {
    const body: TimeEntryBody = {
        ...startBodyFrom(entry, entry.start),
        end: entry.end,
    };
    if (entry.notes) {
        body.notes = entry.notes;
    }
    return body;
}

/** "1h 05m", "42m", "0m": short elapsed time for notifications. */
export function formatElapsed(seconds: number): string {
    const totalMinutes = Math.max(0, Math.floor(seconds / 60));
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    if (hours === 0) {
        return `${minutes}m`;
    }
    return `${hours}h ${minutes.toString().padStart(2, '0')}m`;
}

/** Name of an entry in messages: its description in quotes, or a fallback. */
export function entryName(entry: Pick<TimeEntry, 'description' | 'type'>): string {
    const description = entry.description?.trim();
    if (description) {
        return `'${description}'`;
    }
    return entry.type === 'break' ? 'the break' : 'an entry without description';
}

/** "Stopped 'Client call' (1h 05m) and started 'Design review'" */
export function timerSwitchMessage(
    stopped: Pick<TimeEntry, 'description' | 'type'>,
    stoppedSeconds: number,
    started: Pick<TimeEntry, 'description' | 'type'>
): string {
    return `Stopped ${entryName(stopped)} (${formatElapsed(stoppedSeconds)}) and started ${entryName(started)}`;
}

/** "1 time entry", "12 time entries" */
export function timeEntriesCount(count: number): string {
    return count === 1 ? '1 time entry' : `${count} time entries`;
}

/** Title of the confirm dialog before deleting several entries. */
export function deleteConfirmTitle(count: number): string {
    return `Delete ${timeEntriesCount(count)}?`;
}

/** Label of the delete action of a grouped row: "Delete all 3 entries". */
export function deleteGroupLabel(count: number): string {
    return count > 1 ? `Delete all ${count} entries` : 'Delete';
}

/** Deleting more than one entry asks first; a single entry is deleted at once with an Undo. */
export function needsDeleteConfirmation(count: number): boolean {
    return count > 1;
}

export type LockedDayStatus = 'submitted' | 'approved';

/** Hint on a locked day or entry: what it is and where to unlock it. */
export function lockedDayHint(status: LockedDayStatus): string {
    return status === 'approved'
        ? 'Approved. Use Ask to reopen on the Timesheet to change it.'
        : 'Submitted. Withdraw it on the Timesheet to make changes.';
}

export function lockedDayLabel(status: LockedDayStatus): string {
    return status === 'approved' ? 'Approved' : 'Submitted';
}

/**
 * Days (YYYY-MM-DD) that are locked, from the timesheet days of the member. Returned days are
 * not locked; days that are not listed are drafts.
 */
export function lockedDaysFrom(
    days: { date: string; status: string }[] | undefined
): Record<string, LockedDayStatus> {
    const locked: Record<string, LockedDayStatus> = {};
    for (const day of days ?? []) {
        if (day.status === 'submitted' || day.status === 'approved') {
            locked[day.date] = day.status;
        }
    }
    return locked;
}

/** Longest range the timesheet days endpoint reads at once (TimesheetDayIndexRequest::MAX_DAYS). */
export const MAX_TIMESHEET_DAYS_RANGE = 62;

/**
 * Range (inclusive, YYYY-MM-DD) to read the day statuses of the given dates with one request: from the
 * earliest to the latest date, cut to the most recent MAX_TIMESHEET_DAYS_RANGE days.
 */
export function timesheetDaysRange(dates: string[]): { start: string; end: string } | null {
    if (dates.length === 0) {
        return null;
    }
    const sorted = [...dates].sort();
    const end = sorted[sorted.length - 1]!;
    const earliestAllowed = new Date(`${end}T00:00:00Z`);
    earliestAllowed.setUTCDate(earliestAllowed.getUTCDate() - (MAX_TIMESHEET_DAYS_RANGE - 1));
    const earliestAllowedDate = earliestAllowed.toISOString().slice(0, 10);
    const start = sorted[0]! < earliestAllowedDate ? earliestAllowedDate : sorted[0]!;
    return { start, end };
}

/** Name and hint of a tag button: "Add tags", or "Tags: Design, Meeting". */
export function tagButtonLabel(
    tags: { id: string; name: string }[],
    selectedIds: string[]
): string {
    const names = tags.filter((tag) => selectedIds.includes(tag.id)).map((tag) => tag.name);
    return names.length === 0 ? 'Add tags' : `Tags: ${names.join(', ')}`;
}

/** Accessible name of a calendar entry: "Client call, Acme, 9:00–10:30". */
export function calendarEventLabel(
    description: string | null | undefined,
    projectName: string | null | undefined,
    timeRange: string
): string {
    return [description?.trim() || 'No description', projectName || 'No project', timeRange].join(
        ', '
    );
}

/** "Discard running timer (0:42:10)?" */
export function discardTimerTitle(elapsedSeconds: number): string {
    const total = Math.max(0, Math.floor(elapsedSeconds));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = total % 60;
    const pad = (value: number) => value.toString().padStart(2, '0');
    return `Discard running timer (${hours}:${pad(minutes)}:${pad(seconds)})?`;
}

export const DISCARD_TIMER_DESCRIPTION = "The time won't be saved.";
