import { describe, expect, it } from 'vitest';
import type { PlanLine, ProjectPlan } from '@/packages/api/src';
import {
    UndoStack,
    addWeeks,
    adjustedFirmSeconds,
    buildRangeFill,
    cellKey,
    dedupeCells,
    displayTotal,
    findSomeoneForLine,
    findSomeoneQueryString,
    formatHours,
    isLeaveWeek,
    isOverCapacity,
    lineSpan,
    mergeLines,
    mondayOf,
    moveExcessCells,
    pageStart,
    parseHoursInput,
    periodCells,
    periodsForPage,
    previewFit,
    previousCells,
    rangeOf,
    rangeOfPeriods,
    rangeSize,
    removeLine,
    restoreLineCells,
    splitEvenly,
    weeksBetween,
    weeksInMonth,
} from './planGrid';

const H = 3600;

function line(
    id: string,
    weeks: Record<string, number>,
    overrides: Partial<PlanLine> = {}
): PlanLine {
    const entries = Object.entries(weeks).map(([week_start, seconds]) => ({ week_start, seconds }));
    return {
        id,
        project_id: 'project',
        member_id: `member-${id}`,
        member_name: `Person ${id}`,
        member_is_placeholder: false,
        member_job_title: null,
        role_label: null,
        is_tentative: false,
        counts_as_tentative: false,
        note: null,
        sort_order: 0,
        total_seconds: entries.reduce((sum, week) => sum + week.seconds, 0),
        weeks: entries,
        created_at: null,
        updated_at: null,
        ...overrides,
    };
}

function plan(lines: PlanLine[]): ProjectPlan {
    return {
        project: {
            id: 'project',
            name: 'Project',
            is_billable: true,
            starts_on: null,
            ends_on: null,
            plan_status: 'none',
            approved_at: null,
        },
        weeks: [],
        lines,
        members: [],
        actuals: [],
        totals: { planned_seconds: 0 },
        latest_version: null,
        unsaved_change_count: null,
    };
}

describe('weeks and months', () => {
    it('finds the monday of any day', () => {
        expect(mondayOf('2026-12-07')).toBe('2026-12-07'); // monday
        expect(mondayOf('2026-12-13')).toBe('2026-12-07'); // sunday
        expect(mondayOf('2026-12-10')).toBe('2026-12-07');
        expect(mondayOf('2027-01-01')).toBe('2026-12-28'); // across a year
    });

    it('lists the weeks between two dates, both included', () => {
        expect(weeksBetween('2026-12-09', '2026-12-23')).toEqual([
            '2026-12-07',
            '2026-12-14',
            '2026-12-21',
        ]);
        expect(weeksBetween('2026-12-23', '2026-12-09')).toEqual([]);
    });

    it('puts a week in the month its monday is in', () => {
        // December 2026 starts on a tuesday, so the week of Nov 30 belongs to November.
        expect(weeksInMonth('2026-12')).toEqual([
            '2026-12-07',
            '2026-12-14',
            '2026-12-21',
            '2026-12-28',
        ]);
        expect(weeksInMonth('2026-11')).toContain('2026-11-30');
        expect(weeksInMonth('2027-03')).toHaveLength(5);
    });

    it('builds 12 week columns or 6 month columns per page', () => {
        const weeks = periodsForPage('weeks', '2026-12-09');
        expect(weeks).toHaveLength(12);
        expect(weeks[0]).toEqual({ key: '2026-12-07', weeks: ['2026-12-07'] });
        expect(weeks[11]!.key).toBe(addWeeks('2026-12-07', 11));

        const months = periodsForPage('months', '2026-12-09');
        expect(months.map((p) => p.key)).toEqual([
            '2026-12',
            '2027-01',
            '2027-02',
            '2027-03',
            '2027-04',
            '2027-05',
        ]);
        expect(rangeOfPeriods(months)).toEqual({ from: '2026-12-07', to: '2027-05-31' });
    });

    it('pages 12 weeks or 6 months at a time', () => {
        expect(pageStart('weeks', '2026-12-07', 1)).toBe('2027-03-01');
        expect(pageStart('weeks', '2026-12-07', -1)).toBe('2026-09-14');
        expect(pageStart('months', '2026-12-07', 1)).toBe('2027-06-07');
    });
});

describe('even spread', () => {
    it('splits in whole minutes and gives the remainder to the last week', () => {
        expect(splitEvenly(10 * H + 60, 3)).toEqual([12000, 12000, 12060]);
        const split = splitEvenly(120 * H + 7, 7);
        expect(split.reduce((a, b) => a + b, 0)).toBe(120 * H + 7);
        expect(split.slice(0, -1).every((s) => s % 60 === 0)).toBe(true);
    });

    it('handles zero and a single week', () => {
        expect(splitEvenly(0, 4)).toEqual([0, 0, 0, 0]);
        expect(splitEvenly(5 * H, 1)).toEqual([5 * H]);
        expect(splitEvenly(5 * H, 0)).toEqual([]);
    });
});

describe('month to week conversion', () => {
    it('spreads a month value over its weeks', () => {
        const [december] = periodsForPage('months', '2026-12-07');
        const cells = periodCells('a', december!, 40 * H);
        expect(cells.map((c) => c.week_start)).toEqual(december!.weeks);
        expect(cells.map((c) => c.seconds)).toEqual([10 * H, 10 * H, 10 * H, 10 * H]);
    });

    it('a week period is a single cell', () => {
        const [week] = periodsForPage('weeks', '2026-12-07');
        expect(periodCells('a', week!, 7.5 * H)).toEqual([
            { allocation_id: 'a', week_start: '2026-12-07', seconds: 27000 },
        ]);
    });
});

describe('hours input', () => {
    it('parses hours, minutes and mixed input', () => {
        expect(parseHoursInput('7.5')).toBe(27000);
        expect(parseHoursInput('7,5')).toBe(27000);
        expect(parseHoursInput('12')).toBe(12 * H);
        expect(parseHoursInput('7:30')).toBe(27000);
        expect(parseHoursInput('7h 30m')).toBe(27000);
        expect(parseHoursInput('90m')).toBe(5400);
        expect(parseHoursInput('')).toBe(0);
        expect(parseHoursInput('abc')).toBeNull();
        expect(parseHoursInput('-3')).toBeNull();
    });

    it('formats compact hours', () => {
        expect(formatHours(0)).toBe('');
        expect(formatHours(27000)).toBe('7.5');
        expect(formatHours(12 * H)).toBe('12');
        expect(formatHours(900)).toBe('0.25');
    });
});

describe('range fill', () => {
    const periods = periodsForPage('weeks', '2026-12-07');

    it('normalises the range whichever way it was selected', () => {
        expect(rangeOf({ row: 2, col: 5 }, { row: 0, col: 3 })).toEqual({
            top: 0,
            bottom: 2,
            left: 3,
            right: 5,
        });
        expect(rangeSize(rangeOf({ row: 2, col: 5 }, { row: 0, col: 3 }))).toBe(9);
    });

    it('fills every selected line and week with the value', () => {
        const cells = buildRangeFill(
            ['a', 'b', 'c'],
            periods,
            rangeOf({ row: 0, col: 1 }, { row: 1, col: 2 }),
            8 * H
        );
        expect(cells).toEqual([
            { allocation_id: 'a', week_start: '2026-12-14', seconds: 8 * H },
            { allocation_id: 'a', week_start: '2026-12-21', seconds: 8 * H },
            { allocation_id: 'b', week_start: '2026-12-14', seconds: 8 * H },
            { allocation_id: 'b', week_start: '2026-12-21', seconds: 8 * H },
        ]);
    });

    it('fills months by spreading over their weeks', () => {
        const months = periodsForPage('months', '2026-12-07');
        const cells = buildRangeFill(
            ['a'],
            months,
            rangeOf({ row: 0, col: 0 }, { row: 0, col: 0 }),
            4 * H
        );
        expect(cells).toHaveLength(4);
        expect(cells.every((c) => c.seconds === H)).toBe(true);
    });

    it('keeps the last duplicate, like the server', () => {
        expect(
            dedupeCells([
                { allocation_id: 'a', week_start: '2026-12-07', seconds: 1 },
                { allocation_id: 'b', week_start: '2026-12-07', seconds: 2 },
                { allocation_id: 'a', week_start: '2026-12-07', seconds: 3 },
            ])
        ).toEqual([
            { allocation_id: 'b', week_start: '2026-12-07', seconds: 2 },
            { allocation_id: 'a', week_start: '2026-12-07', seconds: 3 },
        ]);
    });
});

describe('undo', () => {
    it('is last in, first out and bounded', () => {
        const stack = new UndoStack<number>(3);
        [1, 2, 3, 4].forEach((n) => stack.push(n));
        expect(stack.size).toBe(3);
        expect(stack.pop()).toBe(4);
        expect(stack.pop()).toBe(3);
        expect(stack.pop()).toBe(2);
        expect(stack.pop()).toBeUndefined();
    });

    it('remembers the values shown before an edit, pending edits included', () => {
        const a = line('a', { '2026-12-07': 8 * H });
        const pending = new Map([[cellKey('a', '2026-12-14'), 4 * H]]);
        expect(
            previousCells(
                [a],
                [
                    { allocation_id: 'a', week_start: '2026-12-07', seconds: 0 },
                    { allocation_id: 'a', week_start: '2026-12-14', seconds: 0 },
                    { allocation_id: 'a', week_start: '2026-12-21', seconds: 2 * H },
                ],
                pending
            )
        ).toEqual([
            { allocation_id: 'a', week_start: '2026-12-07', seconds: 8 * H },
            { allocation_id: 'a', week_start: '2026-12-14', seconds: 4 * H },
            { allocation_id: 'a', week_start: '2026-12-21', seconds: 0 },
        ]);
    });

    it('restores a line after a row action', () => {
        const before = line('a', { '2026-12-07': 8 * H, '2026-12-14': 8 * H });
        const after = line('a', { '2026-12-14': 8 * H, '2026-12-21': 8 * H }); // shifted a week
        expect(restoreLineCells('a', before, after)).toEqual([
            { allocation_id: 'a', week_start: '2026-12-07', seconds: 8 * H },
            { allocation_id: 'a', week_start: '2026-12-21', seconds: 0 },
        ]);
    });

    it('applies pending edits to the line total', () => {
        const a = line('a', { '2026-12-07': 8 * H, '2026-12-14': 8 * H });
        const pending = new Map([
            [cellKey('a', '2026-12-07'), 2 * H],
            [cellKey('a', '2026-12-28'), 5 * H],
            [cellKey('b', '2026-12-07'), 40 * H],
        ]);
        expect(displayTotal(a, pending)).toBe(15 * H);
    });
});

describe('capacity', () => {
    const load = {
        capacity_seconds: 32 * H,
        firm_seconds: 36 * H,
        leave_days: 0,
    };

    it('flags firm load over capacity', () => {
        expect(isOverCapacity(load)).toBe(true);
        expect(isOverCapacity({ ...load, firm_seconds: 32 * H })).toBe(false);
    });

    it('adjusts the firm load for a pending edit of a firm line only', () => {
        expect(adjustedFirmSeconds(load, 10 * H, 6 * H, false)).toBe(32 * H);
        expect(adjustedFirmSeconds(load, 10 * H, 6 * H, true)).toBe(36 * H);
    });

    it('treats leave or zero capacity as a leave week', () => {
        expect(isLeaveWeek({ leave_days: 2, capacity_seconds: 16 * H })).toBe(true);
        expect(isLeaveWeek({ leave_days: 0, capacity_seconds: 0 })).toBe(true);
        expect(isLeaveWeek({ leave_days: 0, capacity_seconds: 40 * H })).toBe(false);
    });

    it('moves only the excess (at most the line hours) to the next week', () => {
        expect(moveExcessCells('a', '2026-12-07', 16 * H, 2 * H, 36 * H, 32 * H)).toEqual([
            { allocation_id: 'a', week_start: '2026-12-07', seconds: 12 * H },
            { allocation_id: 'a', week_start: '2026-12-14', seconds: 6 * H },
        ]);
        expect(moveExcessCells('a', '2026-12-07', 2 * H, 0, 36 * H, 32 * H)[0]!.seconds).toBe(0);
        expect(moveExcessCells('a', '2026-12-07', 8 * H, 0, 30 * H, 32 * H)).toEqual([]);
    });

    it('previews whether an even spread fits', () => {
        const weeks = {
            '2026-12-07': { firm_seconds: 20 * H, capacity_seconds: 40 * H },
            '2026-12-14': { firm_seconds: 35 * H, capacity_seconds: 40 * H },
        };
        expect(previewFit(20 * H, '2026-12-07', '2026-12-18', weeks)).toEqual({
            fits: false,
            weeks: 2,
            perWeekSeconds: 10 * H,
            firstOverWeek: '2026-12-14',
        });
        expect(previewFit(8 * H, '2026-12-07', '2026-12-18', weeks)?.fits).toBe(true);
        expect(previewFit(20 * H, '2026-12-07', '2026-12-18', weeks, true)?.fits).toBe(true);
        expect(previewFit(20 * H, '2026-12-07', '2026-12-18', null)?.fits).toBe(true);
        expect(previewFit(20 * H, '2026-12-18', '2026-12-07', weeks)).toBeNull();
    });
});

describe('cache merging', () => {
    it('replaces changed lines, adds new ones and keeps the order', () => {
        const a = line('a', {}, { sort_order: 1 });
        const b = line('b', {}, { sort_order: 2 });
        const changedA = line('a', { '2026-12-07': H }, { sort_order: 1 });
        const c = line('c', {}, { sort_order: 3 });
        const merged = mergeLines(plan([a, b]), [c, changedA]);
        expect(merged.lines.map((l) => l.id)).toEqual(['a', 'b', 'c']);
        expect(merged.lines[0]!.total_seconds).toBe(H);
        expect(removeLine(merged, 'b').lines.map((l) => l.id)).toEqual(['a', 'c']);
    });

    it('finds the planned span of a line', () => {
        expect(lineSpan(line('a', { '2026-12-21': H, '2026-12-07': H, '2026-12-14': 0 }))).toEqual({
            first: '2026-12-07',
            last: '2026-12-21',
        });
        expect(lineSpan(line('a', {}))).toBeNull();
    });
});

describe('find someone', () => {
    it('builds the Team view query, leaving out what is unknown', () => {
        expect(
            findSomeoneQueryString({
                role: 'Video Editor',
                secondsPerWeek: 7.5 * H,
                from: '2026-12-07',
                to: '2026-12-13',
            })
        ).toBe('?role=Video+Editor&hours=7.5&from=2026-12-07&to=2026-12-13');
        expect(findSomeoneQueryString({})).toBe('');
    });

    it('uses a role line’s average week and planned span', () => {
        const designer = line(
            'r',
            { '2026-12-07': 10 * H, '2026-12-14': 0, '2026-12-21': 20 * H },
            { member_id: null, role_label: 'Designer' }
        );
        expect(findSomeoneForLine(designer, { starts_on: null, ends_on: null })).toEqual({
            role: 'Designer',
            secondsPerWeek: 15 * H,
            from: '2026-12-07',
            to: '2026-12-27',
        });
        expect(
            findSomeoneForLine(line('e', {}, { member_id: null, role_label: 'PM' }), {
                starts_on: '2027-01-04',
                ends_on: '2027-01-29',
            })
        ).toMatchObject({ secondsPerWeek: null, from: '2027-01-04', to: '2027-01-29' });
    });
});
