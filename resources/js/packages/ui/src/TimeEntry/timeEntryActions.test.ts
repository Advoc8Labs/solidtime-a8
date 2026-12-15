import { describe, expect, it } from 'vitest';
import type { TimeEntry } from '@/packages/api/src';
import {
    calendarEventLabel,
    deleteConfirmTitle,
    deleteGroupLabel,
    discardTimerTitle,
    entryName,
    formatElapsed,
    lockedDayHint,
    lockedDayLabel,
    lockedDaysFrom,
    needsDeleteConfirmation,
    restoreBodyFrom,
    rowTimerAction,
    startBodyFrom,
    tagButtonLabel,
    timerSwitchMessage,
    timesheetDaysRange,
} from './timeEntryActions';

function entry(overrides: Partial<TimeEntry> = {}): TimeEntry {
    return {
        id: 'entry-1',
        start: '2026-12-14T09:00:00Z',
        end: '2026-12-14T10:30:00Z',
        duration: 5400,
        description: 'Client call',
        project_id: 'project-1',
        task_id: 'task-1',
        organization_id: 'organization-1',
        user_id: 'user-1',
        tags: ['tag-1'],
        billable: true,
        type: 'work',
        ...overrides,
    } as TimeEntry;
}

describe('rowTimerAction', () => {
    it('only stops the running entry and starts a new timer from any other', () => {
        expect(rowTimerAction(entry({ end: null }))).toBe('stop');
        expect(rowTimerAction(entry())).toBe('start');
    });
});

describe('startBodyFrom', () => {
    it('copies the details of a work entry into a running timer', () => {
        const source = entry();
        const body = startBodyFrom(source, '2026-12-15T08:00:00Z');
        expect(body).toEqual({
            start: '2026-12-15T08:00:00Z',
            end: null,
            billable: true,
            type: 'work',
            description: 'Client call',
            project_id: 'project-1',
            task_id: 'task-1',
            tags: ['tag-1'],
        });
        // The tags are a copy, not the entry's own array
        expect(body.tags).not.toBe(source.tags);
    });

    it('leaves project, task and tags out of a break, which the API refuses', () => {
        const body = startBodyFrom(entry({ type: 'break' }), '2026-12-15T12:00:00Z');
        expect(body).toEqual({
            start: '2026-12-15T12:00:00Z',
            end: null,
            billable: false,
            type: 'break',
            description: 'Client call',
        });
    });
});

describe('restoreBodyFrom', () => {
    it('recreates an entry with its own times and notes', () => {
        const body = restoreBodyFrom({ ...entry(), notes: 'Agenda' });
        expect(body.start).toBe('2026-12-14T09:00:00Z');
        expect(body.end).toBe('2026-12-14T10:30:00Z');
        expect(body.notes).toBe('Agenda');
        expect(body.project_id).toBe('project-1');
    });

    it('leaves empty notes out', () => {
        expect(restoreBodyFrom({ ...entry(), notes: null })).not.toHaveProperty('notes');
    });
});

describe('notifications', () => {
    it('formats elapsed time', () => {
        expect(formatElapsed(0)).toBe('0m');
        expect(formatElapsed(42 * 60 + 30)).toBe('42m');
        expect(formatElapsed(65 * 60)).toBe('1h 05m');
        expect(formatElapsed(-10)).toBe('0m');
    });

    it('names entries without a description', () => {
        expect(entryName(entry({ description: '  ' }))).toBe('an entry without description');
        expect(entryName(entry({ description: null, type: 'break' }))).toBe('the break');
    });

    it('says what was stopped and what was started', () => {
        expect(
            timerSwitchMessage(
                entry({ description: 'Client call' }),
                65 * 60,
                entry({ description: 'Design review' })
            )
        ).toBe("Stopped 'Client call' (1h 05m) and started 'Design review'");
    });
});

describe('deleting', () => {
    it('asks first only for more than one entry', () => {
        expect(needsDeleteConfirmation(1)).toBe(false);
        expect(needsDeleteConfirmation(2)).toBe(true);
        expect(deleteConfirmTitle(12)).toBe('Delete 12 time entries?');
        expect(deleteConfirmTitle(1)).toBe('Delete 1 time entry?');
    });

    it('labels the delete of a group with its size', () => {
        expect(deleteGroupLabel(3)).toBe('Delete all 3 entries');
        expect(deleteGroupLabel(1)).toBe('Delete');
    });

    it('shows the elapsed time when discarding the running timer', () => {
        expect(discardTimerTitle(42 * 60 + 10)).toBe('Discard running timer (0:42:10)?');
        expect(discardTimerTitle(3 * 3600 + 5)).toBe('Discard running timer (3:00:05)?');
    });
});

describe('locked timesheet days', () => {
    it('keeps only submitted and approved days', () => {
        expect(
            lockedDaysFrom([
                { date: '2026-12-14', status: 'submitted' },
                { date: '2026-12-15', status: 'approved' },
                { date: '2026-12-16', status: 'draft' },
                { date: '2026-12-17', status: 'returned' },
            ])
        ).toEqual({ '2026-12-14': 'submitted', '2026-12-15': 'approved' });
        expect(lockedDaysFrom(undefined)).toEqual({});
    });

    it('says where to unlock a day', () => {
        expect(lockedDayHint('submitted')).toBe(
            'Submitted. Withdraw it on the Timesheet to make changes.'
        );
        expect(lockedDayHint('approved')).toBe(
            'Approved. Use Ask to reopen on the Timesheet to change it.'
        );
        expect(lockedDayLabel('approved')).toBe('Approved');
    });

    it('reads the shown days in one range', () => {
        expect(timesheetDaysRange([])).toBeNull();
        expect(timesheetDaysRange(['2026-12-16', '2026-12-14', '2026-12-15'])).toEqual({
            start: '2026-12-14',
            end: '2026-12-16',
        });
    });

    it('cuts the range to the most recent 62 days', () => {
        expect(timesheetDaysRange(['2026-01-01', '2026-12-15'])).toEqual({
            start: '2026-10-15',
            end: '2026-12-15',
        });
    });
});

describe('labels', () => {
    const tags = [
        { id: 'a', name: 'Design' },
        { id: 'b', name: 'Meeting' },
    ];

    it('names the tag button by its tags', () => {
        expect(tagButtonLabel(tags, [])).toBe('Add tags');
        expect(tagButtonLabel(tags, ['a', 'b'])).toBe('Tags: Design, Meeting');
        expect(tagButtonLabel(tags, ['unknown'])).toBe('Add tags');
    });

    it('names a calendar entry by description, project and time', () => {
        expect(calendarEventLabel('Client call', 'Acme', '09:00–10:30')).toBe(
            'Client call, Acme, 09:00–10:30'
        );
        expect(calendarEventLabel('', null, '09:00–now')).toBe(
            'No description, No project, 09:00–now'
        );
    });
});
