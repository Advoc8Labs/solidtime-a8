/**
 * Pure logic behind the Plan tab grid: week and month periods, even spreads, range fills,
 * the undo stack and capacity checks. No Vue or API imports here, so it stays unit-testable.
 *
 * Dates are `YYYY-MM-DD` strings. Weeks are ISO weeks stored as their Monday (D13).
 */
import type { PlanCell, PlanLine, PlanMemberWeek, ProjectPlan } from '@/packages/api/src';

export const WEEKS_PER_PAGE = 12;
export const MONTHS_PER_PAGE = 6;
export const MAX_CELL_SECONDS = 604800;

export type PlanViewMode = 'weeks' | 'months';

/** A grid column: one week, or one month made of the weeks whose monday is in it. */
export interface PlanPeriod {
    key: string;
    weeks: string[];
}

// ---------------------------------------------------------------------------------------------
// Dates
// ---------------------------------------------------------------------------------------------

function toUtcDate(date: string): Date {
    const [year, month, day] = date.slice(0, 10).split('-').map(Number);
    return new Date(Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1));
}

function fromUtcDate(date: Date): string {
    return date.toISOString().slice(0, 10);
}

export function addDays(date: string, days: number): string {
    const d = toUtcDate(date);
    d.setUTCDate(d.getUTCDate() + days);
    return fromUtcDate(d);
}

/** The monday of the ISO week the date is in. */
export function mondayOf(date: string): string {
    const d = toUtcDate(date);
    const offset = (d.getUTCDay() + 6) % 7; // monday = 0 … sunday = 6
    d.setUTCDate(d.getUTCDate() - offset);
    return fromUtcDate(d);
}

export function addWeeks(monday: string, weeks: number): string {
    return addDays(monday, weeks * 7);
}

/** Mondays from the week of `from` to the week of `to`, both included. Empty if `to` is before `from`. */
export function weeksBetween(from: string, to: string): string[] {
    const start = mondayOf(from);
    const end = mondayOf(to);
    const weeks: string[] = [];
    for (let week = start; week <= end; week = addWeeks(week, 1)) {
        weeks.push(week);
    }
    return weeks;
}

/** The month a week belongs to (`YYYY-MM`): the month its monday is in (R1). */
export function monthOfWeek(monday: string): string {
    return monday.slice(0, 7);
}

export function addMonths(month: string, months: number): string {
    const [year, m] = month.split('-').map(Number);
    const d = new Date(Date.UTC(year ?? 1970, (m ?? 1) - 1 + months, 1));
    return fromUtcDate(d).slice(0, 7);
}

/** All mondays that fall in a month (`YYYY-MM`). */
export function weeksInMonth(month: string): string[] {
    const first = `${month}-01`;
    let monday = mondayOf(first);
    if (monday < first) {
        monday = addWeeks(monday, 1);
    }
    const weeks: string[] = [];
    for (let week = monday; monthOfWeek(week) === month; week = addWeeks(week, 1)) {
        weeks.push(week);
    }
    return weeks;
}

/** The columns of a page: 12 weeks, or 6 months, starting at the week (or the month of the week) `start`. */
export function periodsForPage(mode: PlanViewMode, start: string): PlanPeriod[] {
    if (mode === 'weeks') {
        const monday = mondayOf(start);
        return Array.from({ length: WEEKS_PER_PAGE }, (_, i) => {
            const week = addWeeks(monday, i);
            return { key: week, weeks: [week] };
        });
    }
    const firstMonth = monthOfWeek(mondayOf(start));
    return Array.from({ length: MONTHS_PER_PAGE }, (_, i) => {
        const month = addMonths(firstMonth, i);
        return { key: month, weeks: weeksInMonth(month) };
    });
}

/** The `from`/`to` to fetch for a set of periods (capacity and load only cover this range). */
export function rangeOfPeriods(periods: PlanPeriod[]): { from: string; to: string } | null {
    const weeks = periods.flatMap((period) => period.weeks);
    if (weeks.length === 0) return null;
    return { from: weeks[0]!, to: weeks[weeks.length - 1]! };
}

/** Where the next or previous page starts. */
export function pageStart(mode: PlanViewMode, start: string, direction: 1 | -1): string {
    if (mode === 'weeks') {
        return addWeeks(mondayOf(start), direction * WEEKS_PER_PAGE);
    }
    const month = addMonths(monthOfWeek(mondayOf(start)), direction * MONTHS_PER_PAGE);
    return weeksInMonth(month)[0]!;
}

// ---------------------------------------------------------------------------------------------
// Seconds and hours
// ---------------------------------------------------------------------------------------------

/**
 * Splits seconds evenly over `count` weeks in whole minutes; the remainder goes to the last week so the
 * total is exact. Same rule as `WeekService::evenSplit` on the server.
 */
export function splitEvenly(seconds: number, count: number): number[] {
    if (count < 1) return [];
    const total = Math.max(0, Math.round(seconds));
    const perWeek = Math.floor(Math.floor(total / 60) / count) * 60;
    const split = Array.from({ length: count }, () => perWeek);
    split[count - 1] = total - perWeek * (count - 1);
    return split;
}

/**
 * Parses what someone typed into a plan cell. Plain numbers are hours ("7.5", "7,5"), "7:30" is hours and
 * minutes, and "7h 30m", "90m" work too. Empty means 0. Returns null for anything else. Rounded to whole minutes.
 */
export function parseHoursInput(input: string): number | null {
    const text = input.trim().toLowerCase();
    if (text === '' || text === '-') return 0;
    let hours: number | null = null;
    let match: RegExpMatchArray | null;
    if ((match = text.match(/^(\d+(?:[.,]\d+)?|[.,]\d+)\s*h?$/))) {
        hours = parseFloat(match[1]!.replace(',', '.'));
    } else if ((match = text.match(/^(\d+):(\d{1,2})$/))) {
        hours = Number(match[1]) + Number(match[2]) / 60;
    } else if ((match = text.match(/^(?:(\d+(?:[.,]\d+)?)\s*h)?\s*(?:(\d+)\s*m(?:in)?)?$/))) {
        if (match[1] === undefined && match[2] === undefined) return null;
        hours = parseFloat((match[1] ?? '0').replace(',', '.')) + Number(match[2] ?? 0) / 60;
    }
    if (hours === null || !Number.isFinite(hours) || hours < 0) return null;
    return Math.round(hours * 60) * 60;
}

/** Compact hours for a grid cell: "7.5", "12", "0.25"; empty for 0. */
export function formatHours(seconds: number): string {
    if (!seconds) return '';
    const hours = Math.round((seconds / 3600) * 100) / 100;
    return String(hours);
}

// ---------------------------------------------------------------------------------------------
// Line values
// ---------------------------------------------------------------------------------------------

export function cellKey(allocationId: string, week: string): string {
    return `${allocationId}|${week}`;
}

export function lineWeekMap(line: Pick<PlanLine, 'weeks'>): Record<string, number> {
    const map: Record<string, number> = {};
    for (const week of line.weeks) {
        map[week.week_start] = week.seconds;
    }
    return map;
}

/**
 * The seconds a line shows for a week: the pending (optimistic) value if there is one, else the stored one.
 */
export function displaySeconds(
    line: Pick<PlanLine, 'id' | 'weeks'>,
    week: string,
    pending: ReadonlyMap<string, number>,
    weekMap: Record<string, number> = lineWeekMap(line)
): number {
    const key = cellKey(line.id, week);
    return pending.has(key) ? pending.get(key)! : (weekMap[week] ?? 0);
}

/** A line's total, with pending edits applied. */
export function displayTotal(line: PlanLine, pending: ReadonlyMap<string, number>): number {
    const weekMap = lineWeekMap(line);
    let total = line.total_seconds;
    for (const [key, seconds] of pending) {
        const [allocationId, week] = key.split('|');
        if (allocationId === line.id && week !== undefined) {
            total += seconds - (weekMap[week] ?? 0);
        }
    }
    return total;
}

/** Cells that set every week of a period to an even split of `seconds`. */
export function periodCells(allocationId: string, period: PlanPeriod, seconds: number): PlanCell[] {
    const split = splitEvenly(
        Math.min(seconds, MAX_CELL_SECONDS * period.weeks.length),
        period.weeks.length
    );
    return period.weeks.map((week, i) => ({
        allocation_id: allocationId,
        week_start: week,
        seconds: Math.min(split[i] ?? 0, MAX_CELL_SECONDS),
    }));
}

export interface GridPosition {
    row: number;
    col: number;
}

export interface GridRange {
    top: number;
    bottom: number;
    left: number;
    right: number;
}

export function rangeOf(anchor: GridPosition, focus: GridPosition): GridRange {
    return {
        top: Math.min(anchor.row, focus.row),
        bottom: Math.max(anchor.row, focus.row),
        left: Math.min(anchor.col, focus.col),
        right: Math.max(anchor.col, focus.col),
    };
}

export function inRange(range: GridRange, position: GridPosition): boolean {
    return (
        position.row >= range.top &&
        position.row <= range.bottom &&
        position.col >= range.left &&
        position.col <= range.right
    );
}

export function rangeSize(range: GridRange): number {
    return (range.bottom - range.top + 1) * (range.right - range.left + 1);
}

/**
 * The cells for typing one value into a selected range: every selected period of every selected line
 * gets the value (a month spreads it over its weeks).
 */
export function buildRangeFill(
    lineIds: string[],
    periods: PlanPeriod[],
    range: GridRange,
    seconds: number
): PlanCell[] {
    const cells: PlanCell[] = [];
    for (let row = range.top; row <= range.bottom; row++) {
        const allocationId = lineIds[row];
        if (allocationId === undefined) continue;
        for (let col = range.left; col <= range.right; col++) {
            const period = periods[col];
            if (period === undefined) continue;
            cells.push(...periodCells(allocationId, period, seconds));
        }
    }
    return cells;
}

/** Keeps the last cell per allocation and week, like the server does for duplicates in a batch. */
export function dedupeCells(cells: PlanCell[]): PlanCell[] {
    const byKey = new Map<string, PlanCell>();
    for (const cell of cells) {
        const key = cellKey(cell.allocation_id, cell.week_start);
        byKey.delete(key);
        byKey.set(key, cell);
    }
    return [...byKey.values()];
}

/** The values the given cells have now (pending edits included), to undo a change to them. */
export function previousCells(
    lines: PlanLine[],
    cells: PlanCell[],
    pending: ReadonlyMap<string, number>
): PlanCell[] {
    const linesById = new Map(lines.map((line) => [line.id, line]));
    const weekMaps = new Map<string, Record<string, number>>();
    return dedupeCells(cells).map((cell) => {
        const line = linesById.get(cell.allocation_id);
        let seconds = 0;
        if (line) {
            if (!weekMaps.has(line.id)) weekMaps.set(line.id, lineWeekMap(line));
            seconds = displaySeconds(line, cell.week_start, pending, weekMaps.get(line.id));
        }
        return { allocation_id: cell.allocation_id, week_start: cell.week_start, seconds };
    });
}

/**
 * Cells that put a line back to how it was: every week of `before`, and 0 for weeks only `after` has.
 * Used to undo row actions (shift, stretch, spread, total) through the cells endpoint.
 */
export function restoreLineCells(
    allocationId: string,
    before: Pick<PlanLine, 'weeks'>,
    after: Pick<PlanLine, 'weeks'>
): PlanCell[] {
    const beforeMap = lineWeekMap(before);
    const afterMap = lineWeekMap(after);
    const weeks = new Set([...Object.keys(beforeMap), ...Object.keys(afterMap)]);
    const cells: PlanCell[] = [];
    for (const week of [...weeks].sort()) {
        const seconds = beforeMap[week] ?? 0;
        if (seconds !== (afterMap[week] ?? 0)) {
            cells.push({ allocation_id: allocationId, week_start: week, seconds });
        }
    }
    return cells;
}

// ---------------------------------------------------------------------------------------------
// Cache merging
// ---------------------------------------------------------------------------------------------

/** Replaces changed lines by id and adds new ones, keeping the plan's order. */
export function mergeLines(plan: ProjectPlan, changed: PlanLine[]): ProjectPlan {
    const changedById = new Map(changed.map((line) => [line.id, line]));
    const lines = plan.lines.map((line) => changedById.get(line.id) ?? line);
    const known = new Set(plan.lines.map((line) => line.id));
    for (const line of changed) {
        if (!known.has(line.id)) lines.push(line);
    }
    lines.sort((a, b) => a.sort_order - b.sort_order);
    return { ...plan, lines };
}

export function removeLine(plan: ProjectPlan, allocationId: string): ProjectPlan {
    return { ...plan, lines: plan.lines.filter((line) => line.id !== allocationId) };
}

// ---------------------------------------------------------------------------------------------
// Undo
// ---------------------------------------------------------------------------------------------

/** A bounded LIFO of undo entries. */
export class UndoStack<T> {
    private entries: T[] = [];

    constructor(private readonly limit = 50) {}

    push(entry: T): void {
        this.entries.push(entry);
        if (this.entries.length > this.limit) {
            this.entries.shift();
        }
    }

    pop(): T | undefined {
        return this.entries.pop();
    }

    peek(): T | undefined {
        return this.entries[this.entries.length - 1];
    }

    get size(): number {
        return this.entries.length;
    }

    clear(): void {
        this.entries = [];
    }
}

// ---------------------------------------------------------------------------------------------
// Capacity (§6: over 100% of capacity is a red cell; leave is a hatched cell)
// ---------------------------------------------------------------------------------------------

/** The member's firm load in a week, adjusted for a pending edit of this (firm) line. */
export function adjustedFirmSeconds(
    memberWeek: Pick<PlanMemberWeek, 'firm_seconds'>,
    storedSeconds: number,
    shownSeconds: number,
    lineIsTentative: boolean
): number {
    return memberWeek.firm_seconds + (lineIsTentative ? 0 : shownSeconds - storedSeconds);
}

export function isOverCapacity(
    memberWeek: Pick<PlanMemberWeek, 'firm_seconds' | 'capacity_seconds'>,
    firmSeconds: number = memberWeek.firm_seconds
): boolean {
    return firmSeconds > memberWeek.capacity_seconds;
}

export function isLeaveWeek(
    memberWeek: Pick<PlanMemberWeek, 'leave_days' | 'capacity_seconds'>
): boolean {
    return memberWeek.leave_days > 0 || memberWeek.capacity_seconds === 0;
}

/**
 * "Move excess to next week": takes the part of this line's hours that is over capacity (at most what the
 * line has in that week) and adds it to the line's next week.
 */
export function moveExcessCells(
    allocationId: string,
    week: string,
    lineSeconds: number,
    nextWeekSeconds: number,
    firmSeconds: number,
    capacitySeconds: number
): PlanCell[] {
    const excess = Math.min(lineSeconds, Math.max(0, firmSeconds - capacitySeconds));
    if (excess <= 0) return [];
    return [
        { allocation_id: allocationId, week_start: week, seconds: lineSeconds - excess },
        {
            allocation_id: allocationId,
            week_start: addWeeks(week, 1),
            seconds: Math.min(nextWeekSeconds + excess, MAX_CELL_SECONDS),
        },
    ];
}

export interface FitPreview {
    fits: boolean;
    weeks: number;
    perWeekSeconds: number;
    /** The first week where the person would be over capacity, if any. */
    firstOverWeek: string | null;
}

/**
 * Whether spreading `totalSeconds` evenly from `from` to `to` fits the person's capacity, given their load per
 * week. Weeks without load data are not judged. Returns null for an empty range.
 */
export function previewFit(
    totalSeconds: number,
    from: string,
    to: string,
    memberWeeks: Record<string, Pick<PlanMemberWeek, 'firm_seconds' | 'capacity_seconds'>> | null,
    tentative = false
): FitPreview | null {
    const weeks = weeksBetween(from, to);
    if (weeks.length === 0) return null;
    const split = splitEvenly(totalSeconds, weeks.length);
    let firstOverWeek: string | null = null;
    if (memberWeeks && !tentative) {
        for (const [i, week] of weeks.entries()) {
            const load = memberWeeks[week];
            if (load && load.firm_seconds + (split[i] ?? 0) > load.capacity_seconds) {
                firstOverWeek = week;
                break;
            }
        }
    }
    return {
        fits: firstOverWeek === null,
        weeks: weeks.length,
        perWeekSeconds: split[0] ?? 0,
        firstOverWeek,
    };
}

// ---------------------------------------------------------------------------------------------
// Row menu
// ---------------------------------------------------------------------------------------------

/** What the add modal does: add a person line, add a role line, or assign a person to a role line. */
export type PlanAddMode = 'person' | 'role' | 'assign';

export type PlanRowAction =
    | { type: 'shift'; weeks: number }
    | { type: 'stretch'; ends_on: string; starts_on: string | null }
    | { type: 'spread' }
    | { type: 'split'; percent: number; member_id: string | null; role_label: string | null }
    | { type: 'tentative'; value: boolean }
    | { type: 'note'; note: string | null }
    | { type: 'assign' }
    | { type: 'remove' };

/** First and last planned week of a line (weeks with time), or null when the line is empty. */
export function lineSpan(line: Pick<PlanLine, 'weeks'>): { first: string; last: string } | null {
    const weeks = line.weeks
        .filter((week) => week.seconds > 0)
        .map((week) => week.week_start)
        .sort();
    if (weeks.length === 0) return null;
    return { first: weeks[0]!, last: weeks[weeks.length - 1]! };
}

// ---------------------------------------------------------------------------------------------
// "Find someone" (links to the Team view, which highlights matching people)
// ---------------------------------------------------------------------------------------------

export interface FindSomeoneQuery {
    role?: string | null;
    /** Hours needed per week, in seconds. */
    secondsPerWeek?: number | null;
    from?: string | null;
    to?: string | null;
}

/** The query string for the Team view: `role`, `hours` (per week, decimals ok), `from`, `to`; all optional. */
export function findSomeoneQueryString(query: FindSomeoneQuery): string {
    const params = new URLSearchParams();
    if (query.role) params.set('role', query.role);
    if (query.secondsPerWeek && query.secondsPerWeek > 0) {
        params.set('hours', String(Math.round((query.secondsPerWeek / 3600) * 100) / 100));
    }
    if (query.from) params.set('from', query.from);
    if (query.to) params.set('to', query.to);
    const text = params.toString();
    return text ? `?${text}` : '';
}

/** What a role line needs: its role, its average hours per planned week and its planned span (or the window). */
export function findSomeoneForLine(
    line: Pick<PlanLine, 'weeks' | 'role_label' | 'member_job_title'>,
    window: { starts_on: string | null; ends_on: string | null }
): FindSomeoneQuery {
    const span = lineSpan(line);
    const planned = line.weeks.filter((week) => week.seconds > 0);
    const total = planned.reduce((sum, week) => sum + week.seconds, 0);
    return {
        role: line.role_label ?? line.member_job_title,
        secondsPerWeek: planned.length > 0 ? Math.round(total / planned.length) : null,
        from: span?.first ?? window.starts_on,
        to: span ? addDays(span.last, 6) : window.ends_on,
    };
}
