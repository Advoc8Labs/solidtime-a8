import { describe, expect, it } from 'vitest';
import type { TimesheetDay } from '@/packages/api/src';
import {
    approveHint,
    groupTimesheetDays,
    isTimesheetDayLocked,
    lockedReason,
    mergeTimesheetDays,
    mondayOf,
    peopleInTimesheetDays,
    timesheetDayStatusHint,
} from '@/utils/timesheet/useTimesheetApproval';

function day(overrides: Partial<TimesheetDay>): TimesheetDay {
    return {
        id: 'day',
        member_id: 'jo',
        member_name: 'Jo',
        date: '2026-12-14',
        status: 'submitted',
        tracked_seconds: 3600,
        submitted_at: '2026-12-14T17:00:00Z',
        reviewed_at: null,
        reviewed_by_name: null,
        comment: null,
        reopen_requested_at: null,
        reopen_request_message: null,
        ...overrides,
    };
}

describe('mondayOf', () => {
    it('returns the Monday of the week', () => {
        expect(mondayOf('2026-12-14')).toBe('2026-12-14');
        expect(mondayOf('2026-12-17')).toBe('2026-12-14');
        expect(mondayOf('2026-12-20')).toBe('2026-12-14');
        expect(mondayOf('2026-12-21')).toBe('2026-12-21');
    });
});

describe('isTimesheetDayLocked', () => {
    it('locks submitted and approved days only', () => {
        expect(isTimesheetDayLocked(undefined)).toBe(false);
        expect(isTimesheetDayLocked(day({ status: 'submitted' }))).toBe(true);
        expect(isTimesheetDayLocked(day({ status: 'approved' }))).toBe(true);
        expect(isTimesheetDayLocked(day({ status: 'returned' }))).toBe(false);
    });
});

describe('groupTimesheetDays', () => {
    it('groups by person and week, oldest week first, days in order', () => {
        const groups = groupTimesheetDays([
            day({ id: 'a', member_id: 'sam', member_name: 'Sam', date: '2026-12-15' }),
            day({ id: 'b', date: '2026-12-16', tracked_seconds: 1800 }),
            day({ id: 'c', date: '2026-12-14' }),
            day({ id: 'd', date: '2026-12-08' }),
        ]);

        expect(groups.map((g) => [g.memberName, g.weekStart])).toEqual([
            ['Jo', '2026-12-07'],
            ['Jo', '2026-12-14'],
            ['Sam', '2026-12-14'],
        ]);
        expect(groups[1]!.days.map((d) => d.id)).toEqual(['c', 'b']);
        expect(groups[1]!.trackedSeconds).toBe(5400);
        expect(groups[1]!.weekEnd).toBe('2026-12-20');
    });
});

describe('groupTimesheetDays order', () => {
    const days = [
        day({ id: 'old', date: '2026-11-30' }),
        day({ id: 'new', date: '2026-12-14' }),
        day({ id: 'mid', member_id: 'sam', member_name: 'Sam', date: '2026-12-07' }),
    ];

    it('lists the history newest week first', () => {
        expect(groupTimesheetDays(days, 'desc').map((g) => g.weekStart)).toEqual([
            '2026-12-14',
            '2026-12-07',
            '2026-11-30',
        ]);
    });

    it('puts weeks with an open reopen request first', () => {
        const withRequest = [
            ...days,
            day({
                id: 'asked',
                date: '2026-12-01',
                status: 'approved',
                reopen_requested_at: '2026-12-15T09:00:00Z',
            }),
        ];

        const groups = groupTimesheetDays(withRequest, 'desc', true);

        expect(groups.map((g) => [g.weekStart, g.reopenRequested])).toEqual([
            ['2026-11-30', true],
            ['2026-12-14', false],
            ['2026-12-07', false],
        ]);
    });
});

describe('mergeTimesheetDays', () => {
    it('adds the extra days once', () => {
        const merged = mergeTimesheetDays(
            [day({ id: 'a' }), day({ id: 'b' })],
            [day({ id: 'b' }), day({ id: 'c' })]
        );

        expect(merged.map((d) => d.id)).toEqual(['a', 'b', 'c']);
    });
});

describe('peopleInTimesheetDays', () => {
    it('lists each person once, by name', () => {
        const people = peopleInTimesheetDays([
            day({ member_id: 'sam', member_name: 'Sam' }),
            day({ member_id: 'jo', member_name: 'Jo' }),
            day({ member_id: 'sam', member_name: 'Sam' }),
        ]);

        expect(people).toEqual([
            { id: 'jo', name: 'Jo' },
            { id: 'sam', name: 'Sam' },
        ]);
    });
});

describe('timesheetDayStatusHint', () => {
    const format = (timestamp: string) => `<${timestamp.slice(0, 10)}>`;

    it('says who approved the day and when', () => {
        expect(
            timesheetDayStatusHint(
                day({
                    status: 'approved',
                    reviewed_by_name: 'Kat',
                    reviewed_at: '2026-12-12T10:00:00Z',
                }),
                format
            )
        ).toBe('Approved by Kat on <2026-12-12>');
    });

    it('includes the return comment', () => {
        expect(
            timesheetDayStatusHint(
                day({
                    status: 'returned',
                    reviewed_by_name: 'Kat',
                    reviewed_at: '2026-12-12T10:00:00Z',
                    comment: 'Move the kickoff to Acme',
                }),
                format
            )
        ).toBe('Returned by Kat on <2026-12-12>: “Move the kickoff to Acme”');
    });

    it('has nothing to add for a reviewed day without details', () => {
        expect(timesheetDayStatusHint(day({ status: 'approved' }), format)).toBeNull();
        expect(timesheetDayStatusHint(day({ submitted_at: null }), format)).toBeNull();
    });
});

describe('wording', () => {
    it('explains what approving does', () => {
        expect(approveHint('Jo')).toBe(
            'Locks these days and notifies Jo. You can reopen them later from the Approved tab.'
        );
        expect(approveHint('Jo', 1)).toContain('Locks this day');
    });

    it('calls the employee action "Ask to reopen"', () => {
        expect(lockedReason(day({ status: 'approved' }))).toContain('Ask to reopen');
    });
});
