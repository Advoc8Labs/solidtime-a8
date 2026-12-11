import { describe, expect, it } from 'vitest';
import type { TimesheetDay } from '@/packages/api/src';
import {
    groupTimesheetDays,
    isTimesheetDayLocked,
    mondayOf,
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
