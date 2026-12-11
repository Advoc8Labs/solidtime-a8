import { describe, expect, it } from 'vitest';
import type { TeamWeek } from '@/packages/api/src';
import {
    addWeeks,
    bookingCells,
    bookingPlan,
    buildTeamQuery,
    cellLabel,
    defaultRange,
    departmentsOf,
    freeHours,
    hoursToSeconds,
    isDateString,
    isSearchActive,
    loadBucket,
    loadPercent,
    mondayOf,
    normalizeRange,
    orderPeople,
    pageRange,
    parseUrlSearch,
    rowState,
    sundayOf,
    weekCount,
} from './teamView';

const HOUR = 3600;

function week(overrides: Partial<TeamWeek> = {}): TeamWeek {
    return {
        capacity_seconds: 40 * HOUR,
        firm_seconds: 0,
        tentative_seconds: 0,
        unplanned_actual_seconds: 0,
        leave_days: 0,
        holiday_days: 0,
        projects: [],
        ...overrides,
    };
}

describe('week helpers', () => {
    it('finds the monday of any day', () => {
        expect(mondayOf('2026-12-16')).toBe('2026-12-14');
        expect(mondayOf('2026-12-14')).toBe('2026-12-14');
        expect(mondayOf('2026-12-20')).toBe('2026-12-14');
        expect(mondayOf('2027-01-01')).toBe('2026-12-28');
    });

    it('adds weeks across years and finds the sunday', () => {
        expect(addWeeks('2026-12-28', 1)).toBe('2027-01-04');
        expect(addWeeks('2027-01-04', -2)).toBe('2026-12-21');
        expect(sundayOf('2026-12-28')).toBe('2027-01-03');
    });

    it('counts weeks with both ends included', () => {
        expect(weekCount('2026-12-14', '2026-12-14')).toBe(1);
        expect(weekCount('2026-12-16', '2027-02-15')).toBe(10);
        expect(weekCount('2027-01-04', '2026-12-14')).toBe(0);
    });

    it('validates date strings', () => {
        expect(isDateString('2026-12-14')).toBe(true);
        expect(isDateString('2026-02-30')).toBe(false);
        expect(isDateString('14.12.2026')).toBe(false);
        expect(isDateString(null)).toBe(false);
    });
});

describe('week paging', () => {
    it('defaults to the current week and the 9 weeks after it', () => {
        expect(defaultRange('2026-12-16')).toEqual({ from: '2026-12-14', to: '2027-02-15' });
    });

    it('pages by the length of the range', () => {
        const range = { from: '2026-12-14', to: '2027-02-15' };
        expect(pageRange(range, 1)).toEqual({ from: '2027-02-22', to: '2027-04-26' });
        expect(pageRange(range, -1)).toEqual({ from: '2026-10-05', to: '2026-12-07' });
        expect(pageRange({ from: '2027-01-04', to: '2027-01-18' }, 1)).toEqual({
            from: '2027-01-25',
            to: '2027-02-08',
        });
    });

    it('normalises ranges to mondays, at most 52 weeks', () => {
        expect(normalizeRange('2026-12-16', '2027-01-01')).toEqual({
            from: '2026-12-14',
            to: '2026-12-28',
        });
        expect(normalizeRange('2026-12-16', null)).toEqual({
            from: '2026-12-14',
            to: '2027-02-15',
        });
        expect(normalizeRange('2027-01-04', '2026-12-01')).toEqual({
            from: '2027-01-04',
            to: '2027-03-08',
        });
        const long = normalizeRange('2026-01-05', '2028-01-01');
        expect(weekCount(long.from, long.to)).toBe(52);
    });
});

describe('load percent and colour buckets', () => {
    it('computes the firm load in percent of capacity', () => {
        expect(loadPercent(30 * HOUR, 40 * HOUR)).toBe(75);
        expect(loadPercent(0, 40 * HOUR)).toBe(0);
        expect(loadPercent(5 * HOUR, 0)).toBeNull();
    });

    it('buckets under 80% as free, 80-100% as full and above as over', () => {
        expect(loadBucket(week({ firm_seconds: 31 * HOUR }))).toBe('free');
        expect(loadBucket(week({ firm_seconds: 32 * HOUR }))).toBe('full');
        expect(loadBucket(week({ firm_seconds: 40 * HOUR }))).toBe('full');
        expect(loadBucket(week({ firm_seconds: 41 * HOUR }))).toBe('over');
    });

    it('ignores tentative load for the bucket', () => {
        expect(loadBucket(week({ firm_seconds: 10 * HOUR, tentative_seconds: 40 * HOUR }))).toBe(
            'free'
        );
    });

    it('buckets weeks without capacity by leave, planned time or availability', () => {
        expect(loadBucket(week({ capacity_seconds: 0, leave_days: 5 }))).toBe('leave');
        expect(loadBucket(week({ capacity_seconds: 0, holiday_days: 5 }))).toBe('leave');
        expect(loadBucket(week({ capacity_seconds: 0, leave_days: 5, firm_seconds: HOUR }))).toBe(
            'over'
        );
        expect(loadBucket(week({ capacity_seconds: 0 }))).toBe('unavailable');
    });

    it('labels cells with firm percent, tentative percent and days off', () => {
        const label = cellLabel(
            week({
                capacity_seconds: 32 * HOUR,
                firm_seconds: 16 * HOUR,
                tentative_seconds: 8 * HOUR,
                leave_days: 1,
            })
        );
        expect(label.main).toBe('50%');
        expect(label.tentative).toBe('+25% tent.');
        expect(label.title).toContain('16 h firm of 32 h');
        expect(label.title).toContain('1 day leave');
        expect(cellLabel(week()).tentative).toBeNull();
        expect(cellLabel(week({ capacity_seconds: 0, leave_days: 5 })).main).toBe('Leave');
        expect(cellLabel(week({ capacity_seconds: 0, holiday_days: 5 })).main).toBe('Holiday');
        expect(cellLabel(week({ capacity_seconds: 0, firm_seconds: 4 * HOUR })).main).toBe('4 h');
        expect(cellLabel(week({ capacity_seconds: 0 })).main).toBe('–');
    });

    it('rounds free hours down to a quarter hour and never below zero', () => {
        expect(freeHours(week({ firm_seconds: 30 * HOUR + 600 }))).toBe(9.75);
        expect(freeHours(week({ firm_seconds: 50 * HOUR }))).toBe(0);
    });
});

describe('search and match highlighting', () => {
    it('converts hours to whole minutes in seconds', () => {
        expect(hoursToSeconds(15)).toBe(15 * HOUR);
        expect(hoursToSeconds('7,5')).toBe(7.5 * HOUR);
        expect(hoursToSeconds('')).toBeNull();
        expect(hoursToSeconds(-1)).toBeNull();
        expect(hoursToSeconds('abc')).toBeNull();
    });

    it('is active with a role or hours only', () => {
        expect(isSearchActive({ role: ' ', hoursPerWeek: null })).toBe(false);
        expect(isSearchActive({ role: 'Designer', hoursPerWeek: null })).toBe(true);
        expect(isSearchActive({ role: '', hoursPerWeek: 0 })).toBe(true);
    });

    it('builds the API query from range, filters and search', () => {
        expect(
            buildTeamQuery(
                { from: '2027-01-04', to: '2027-02-01' },
                { mine: false, placeholders: false, type: 'freelance', department: ' Studio ' },
                { role: ' Designer ', hoursPerWeek: 15 }
            )
        ).toEqual({
            from: '2027-01-04',
            to: '2027-02-01',
            mine: 'false',
            include_placeholders: 'false',
            type: 'freelance',
            department: 'Studio',
            role: 'Designer',
            min_free_seconds: 15 * HOUR,
        });
        expect(
            buildTeamQuery(
                { from: '2027-01-04', to: '2027-02-01' },
                { mine: true, placeholders: true, type: null, department: null },
                { role: '', hoursPerWeek: null }
            )
        ).toEqual({
            from: '2027-01-04',
            to: '2027-02-01',
            mine: 'true',
            include_placeholders: 'true',
        });
    });

    it('highlights matches and dims the others only while searching', () => {
        expect(rowState({ matches: true }, true)).toBe('match');
        expect(rowState({ matches: false }, true)).toBe('dimmed');
        expect(rowState({ matches: false }, false)).toBe('normal');
    });

    it('floats matches to the top and keeps the most-free order otherwise', () => {
        const people = [
            { name: 'a', matches: false },
            { name: 'b', matches: true },
            { name: 'c', matches: false },
            { name: 'd', matches: true },
        ];
        expect(orderPeople(people, true).map((p) => p.name)).toEqual(['b', 'd', 'a', 'c']);
        expect(orderPeople(people, false).map((p) => p.name)).toEqual(['a', 'b', 'c', 'd']);
    });

    it('lists departments once, sorted', () => {
        expect(
            departmentsOf([
                { department: 'Studio' },
                { department: null },
                { department: 'office' },
                { department: 'studio' },
                { department: ' ' },
            ])
        ).toEqual(['office', 'Studio']);
    });

    it('reads the search from the URL', () => {
        expect(
            parseUrlSearch('?role=Designer&hours=15&from=2027-01-04&to=2027-02-01&mine=false')
        ).toEqual({
            role: 'Designer',
            hoursPerWeek: 15,
            from: '2027-01-04',
            to: '2027-02-01',
            mine: false,
        });
        expect(parseUrlSearch('?hours=abc&from=tomorrow')).toEqual({
            role: '',
            hoursPerWeek: null,
            from: null,
            to: null,
            mine: null,
        });
    });
});

describe('booking', () => {
    it('plans hours per week for a number of weeks', () => {
        expect(bookingPlan('2026-12-16', 12.5, 3)).toEqual({
            total_seconds: 37.5 * HOUR,
            starts_on: '2026-12-14',
            ends_on: '2027-01-03',
            weeks: ['2026-12-14', '2026-12-21', '2026-12-28'],
            secondsPerWeek: 12.5 * HOUR,
        });
    });

    it('adds the booking to an existing line', () => {
        const plan = bookingPlan('2026-12-14', 10, 2);
        expect(
            bookingCells(
                {
                    id: 'line',
                    weeks: [
                        { week_start: '2026-12-07', seconds: 5 * HOUR },
                        { week_start: '2026-12-14', seconds: 4 * HOUR },
                    ],
                },
                plan
            )
        ).toEqual([
            { allocation_id: 'line', week_start: '2026-12-14', seconds: 14 * HOUR },
            { allocation_id: 'line', week_start: '2026-12-21', seconds: 10 * HOUR },
        ]);
    });
});
