import { describe, expect, it } from 'vitest';
import {
    cellAriaLabel,
    copiedEntriesTitle,
    markCellEntryHintSeen,
    pendingDaysHint,
    shouldShowCellEntryHint,
    submitDayDisabledReason,
} from './timesheetHints';

function memoryStorage() {
    const values = new Map<string, string>();
    return {
        getItem: (key: string) => values.get(key) ?? null,
        setItem: (key: string, value: string) => void values.set(key, value),
    };
}

describe('timesheetHints', () => {
    it('names a cell after its row and day', () => {
        expect(cellAriaLabel('Website · Design', '2026-04-13')).toBe(
            'Hours for Website · Design on Mon 13'
        );
    });

    it('counts pending days in singular and plural', () => {
        expect(pendingDaysHint(1)).toBe('1 day with time not yet submitted');
        expect(pendingDaysHint(3)).toBe('3 days with time not yet submitted');
    });

    it('explains why a submit day is disabled', () => {
        const latest = '2026-04-20';
        expect(submitDayDisabledReason('submitted', '2026-04-13', latest)).toBe(
            'Already submitted'
        );
        expect(submitDayDisabledReason('approved', '2026-04-13', latest)).toBe(
            'Approved: use Ask to reopen'
        );
        expect(submitDayDisabledReason(undefined, '2026-04-21', latest)).toBe(
            'You can submit up to 7 days ahead'
        );
        expect(submitDayDisabledReason('returned', '2026-04-13', latest)).toBeNull();
        expect(submitDayDisabledReason(undefined, '2026-04-20', latest)).toBeNull();
    });

    it('shows the cell entry hint once per session', () => {
        const storage = memoryStorage();
        expect(shouldShowCellEntryHint(storage)).toBe(true);
        markCellEntryHintSeen(storage);
        expect(shouldShowCellEntryHint(storage)).toBe(false);
        expect(shouldShowCellEntryHint(null)).toBe(true);
    });

    it('titles the copy result', () => {
        expect(copiedEntriesTitle(1)).toBe('Copied 1 entry from last week');
        expect(copiedEntriesTitle(4)).toBe('Copied 4 entries from last week');
    });
});
