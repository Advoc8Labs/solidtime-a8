import type { TimesheetDayStatus } from '@/packages/api/src';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';

/**
 * A8: the words the Timesheet uses to explain itself (cell names, first-use hint, submit reasons,
 * copy-last-week results). Kept here so the rules they describe stay next to one another and tested.
 */

/** How many days ahead of today a day can be submitted (the server allows today + 1 week). */
export const SUBMIT_DAYS_AHEAD = 7;

/**
 * Shown once per session on the first cell the user focuses. New time is placed by
 * `useTimesheetCellMutations.createCell`: from 09:00 local, or the first free gap after it, and
 * typing more into a filled cell extends its last entry.
 */
export const CELL_ENTRY_HINT =
    'Type hours, e.g. 1.5 or 1:30. New time starts at 9:00, or in the first free gap after it. Adjust exact times in Calendar.';

const CELL_ENTRY_HINT_KEY = 'a8.timesheet.cellEntryHintSeen';

type HintStorage = Pick<Storage, 'getItem' | 'setItem'>;

function sessionStore(): HintStorage | null {
    try {
        return typeof window !== 'undefined' ? window.sessionStorage : null;
    } catch {
        return null;
    }
}

export function shouldShowCellEntryHint(storage: HintStorage | null = sessionStore()): boolean {
    try {
        return storage?.getItem(CELL_ENTRY_HINT_KEY) !== '1';
    } catch {
        return false;
    }
}

export function markCellEntryHintSeen(storage: HintStorage | null = sessionStore()): void {
    try {
        storage?.setItem(CELL_ENTRY_HINT_KEY, '1');
    } catch {
        // Private mode or storage full: the hint may show again, which is harmless
    }
}

/** Accessible name of a timesheet cell: "Hours for Website on Mon 3". */
export function cellAriaLabel(rowLabel: string, date: string): string {
    return `Hours for ${rowLabel} on ${getDayJsInstance()(date).format('ddd D')}`;
}

/** Text on the "Submit timesheet" count badge. */
export function pendingDaysHint(count: number): string {
    return `${count} ${count === 1 ? 'day' : 'days'} with time not yet submitted`;
}

/**
 * Why a day in the submit list can't be ticked, or null when it can. `status` is the day's
 * approval status; a returned day can be submitted again.
 */
export function submitDayDisabledReason(
    status: TimesheetDayStatus | undefined,
    day: string,
    latestSubmittable: string
): string | null {
    if (status === 'submitted') return 'Already submitted';
    if (status === 'approved') return 'Approved: use Ask to reopen';
    if (day > latestSubmittable) return `You can submit up to ${SUBMIT_DAYS_AHEAD} days ahead`;
    return null;
}

/** Toast title after "Copy rows and time entries" created entries. */
export function copiedEntriesTitle(count: number): string {
    return `Copied ${count} ${count === 1 ? 'entry' : 'entries'} from last week`;
}
