import type {
    MemberEmploymentType,
    PlanLine,
    ResourcingTeamQuery,
    TeamPerson,
    TeamWeek,
} from '@/packages/api/src';

/**
 * Pure helpers of the Team view (Pages/Resourcing.vue): week paging, load buckets, search highlighting and booking.
 * Weeks are identified by the date of their monday (YYYY-MM-DD), like the API (D13).
 */

export const TEAM_PAGE_WEEKS = 10;
export const MAX_TEAM_WEEKS = 52;

/** Load under this percent of capacity counts as free-ish, up to 100% as full, above as over capacity. */
export const FULL_THRESHOLD_PERCENT = 80;

const DAY_MS = 24 * 60 * 60 * 1000;

function parseDay(date: string): Date {
    const [year, month, day] = date.split('-').map(Number);
    return new Date(Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1));
}

function formatDay(date: Date): string {
    return date.toISOString().slice(0, 10);
}

export function isDateString(value: unknown): value is string {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return false;
    }
    return formatDay(parseDay(value)) === value;
}

/** Monday of the ISO week that contains the date. */
export function mondayOf(date: string): string {
    const day = parseDay(date);
    const isoDay = day.getUTCDay() === 0 ? 7 : day.getUTCDay();
    return formatDay(new Date(day.getTime() - (isoDay - 1) * DAY_MS));
}

export function addWeeks(date: string, weeks: number): string {
    return formatDay(new Date(parseDay(date).getTime() + weeks * 7 * DAY_MS));
}

/** Sunday of the week that starts on the monday. */
export function sundayOf(monday: string): string {
    return formatDay(new Date(parseDay(mondayOf(monday)).getTime() + 6 * DAY_MS));
}

/** Number of weeks from the week of `from` to the week of `to`, both included (0 if `to` is before `from`). */
export function weekCount(from: string, to: string): number {
    const diff = parseDay(mondayOf(to)).getTime() - parseDay(mondayOf(from)).getTime();
    return diff < 0 ? 0 : Math.round(diff / (7 * DAY_MS)) + 1;
}

/** Local date of a Date as YYYY-MM-DD. */
export function localDateString(date: Date): string {
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${date.getFullYear()}-${month}-${day}`;
}

export type WeekRange = { from: string; to: string };

/** The default range: the current week and the 9 weeks after it. */
export function defaultRange(today: string): WeekRange {
    const from = mondayOf(today);
    return { from, to: addWeeks(from, TEAM_PAGE_WEEKS - 1) };
}

/**
 * Normalises a range to mondays: the end is never before the start, and the range is at most 52 weeks long.
 */
export function normalizeRange(from: string, to: string | null): WeekRange {
    const start = mondayOf(from);
    let end = to !== null ? mondayOf(to) : addWeeks(start, TEAM_PAGE_WEEKS - 1);
    if (end < start) {
        end = addWeeks(start, TEAM_PAGE_WEEKS - 1);
    }
    if (weekCount(start, end) > MAX_TEAM_WEEKS) {
        end = addWeeks(start, MAX_TEAM_WEEKS - 1);
    }
    return { from: start, to: end };
}

/** Moves the range by its own length, forward (1) or back (-1), keeping the length. */
export function pageRange(range: WeekRange, direction: 1 | -1): WeekRange {
    const length = Math.max(1, weekCount(range.from, range.to));
    const from = addWeeks(mondayOf(range.from), direction * length);
    return { from, to: addWeeks(from, length - 1) };
}

export type LoadBucket = 'free' | 'full' | 'over' | 'leave' | 'unavailable';

/** Firm load in percent of capacity, rounded, or null without capacity. */
export function loadPercent(seconds: number, capacitySeconds: number): number | null {
    if (capacitySeconds <= 0) {
        return null;
    }
    return Math.round((seconds / capacitySeconds) * 100);
}

/**
 * Colour bucket of a cell: under 80% free-ish, 80–100% full, over 100% over capacity. Without capacity: leave
 * (all working days on leave or holiday), over (planned anyway) or unavailable (outside the availability window).
 */
export function loadBucket(week: TeamWeek): LoadBucket {
    if (week.capacity_seconds <= 0) {
        if (week.firm_seconds > 0) {
            return 'over';
        }
        if (week.leave_days > 0 || week.holiday_days > 0) {
            return 'leave';
        }
        return 'unavailable';
    }
    const percent = (week.firm_seconds / week.capacity_seconds) * 100;
    if (percent > 100) {
        return 'over';
    }
    if (percent >= FULL_THRESHOLD_PERCENT) {
        return 'full';
    }
    return 'free';
}

/** Tailwind classes of a bucket, in the theme colours of solidtime. */
export const bucketClasses: Record<LoadBucket, string> = {
    free: 'bg-green-500/10 text-text-primary',
    full: 'bg-green-500/30 text-text-primary',
    over: 'bg-red-500/30 text-text-primary',
    leave: 'resourcing-hatched text-text-secondary',
    unavailable: 'bg-tertiary text-text-tertiary',
};

export type CellLabel = {
    /** Main text: firm load in percent, "Leave", "Holiday" or "–" */
    main: string;
    /** "+x% tent." when there is tentative load */
    tentative: string | null;
    /** Tooltip: hours and days off */
    title: string;
};

export function formatHours(seconds: number): string {
    const hours = Math.round((seconds / 3600) * 10) / 10;
    return `${hours} h`;
}

export function cellLabel(week: TeamWeek): CellLabel {
    const firm = loadPercent(week.firm_seconds, week.capacity_seconds);
    const tentative = loadPercent(week.tentative_seconds, week.capacity_seconds);
    const daysOff: string[] = [];
    if (week.leave_days > 0) {
        daysOff.push(`${week.leave_days} ${week.leave_days === 1 ? 'day' : 'days'} leave`);
    }
    if (week.holiday_days > 0) {
        daysOff.push(`${week.holiday_days} ${week.holiday_days === 1 ? 'holiday' : 'holidays'}`);
    }
    const titleParts = [
        `${formatHours(week.firm_seconds)} firm of ${formatHours(week.capacity_seconds)}`,
    ];
    if (week.tentative_seconds > 0) {
        titleParts.push(`${formatHours(week.tentative_seconds)} tentative`);
    }
    if (week.unplanned_actual_seconds > 0) {
        titleParts.push(`${formatHours(week.unplanned_actual_seconds)} tracked without a plan`);
    }
    titleParts.push(...daysOff);

    let main: string;
    if (firm !== null) {
        main = `${firm}%`;
    } else if (week.firm_seconds > 0) {
        main = formatHours(week.firm_seconds);
    } else if (week.leave_days > 0) {
        main = 'Leave';
    } else if (week.holiday_days > 0) {
        main = 'Holiday';
    } else {
        main = '–';
    }

    let tentativeText: string | null = null;
    if (week.tentative_seconds > 0) {
        tentativeText =
            tentative !== null
                ? `+${tentative}% tent.`
                : `+${formatHours(week.tentative_seconds)} tent.`;
    }

    return { main, tentative: tentativeText, title: titleParts.join(' · ') };
}

/** Whether a week has days off that should be hatched. */
export function hasTimeOff(week: TeamWeek): boolean {
    return week.leave_days > 0 || week.holiday_days > 0;
}

export function freeSeconds(week: TeamWeek): number {
    return Math.max(0, week.capacity_seconds - week.firm_seconds);
}

/** Free hours of a week, rounded down to a quarter hour (the default of "Book onto project"). */
export function freeHours(week: TeamWeek): number {
    return Math.floor(freeSeconds(week) / 900) / 4;
}

export type TeamSearch = {
    role: string;
    hoursPerWeek: number | null;
    from: string;
    to: string;
};

export type TeamFilters = {
    mine: boolean;
    /** Placeholder members (people without an account, often freelancers and crew) */
    placeholders: boolean;
    type: MemberEmploymentType | null;
    department: string | null;
};

/** Hours (number or text with a decimal comma) as seconds in whole minutes, null if empty or invalid. */
export function hoursToSeconds(hours: number | string | null): number | null {
    if (hours === null || hours === '') {
        return null;
    }
    const value = typeof hours === 'number' ? hours : Number(String(hours).replace(',', '.'));
    if (!Number.isFinite(value) || value < 0) {
        return null;
    }
    return Math.round(value * 60) * 60;
}

/** Whether a search (role or hours) is active; dates alone only change the visible weeks. */
export function isSearchActive(search: Pick<TeamSearch, 'role' | 'hoursPerWeek'>): boolean {
    return search.role.trim() !== '' || search.hoursPerWeek !== null;
}

/** Query of GET /resourcing/team. The search range is the visible range, so hours are checked in every visible week. */
export function buildTeamQuery(
    range: WeekRange,
    filters: TeamFilters,
    search: Pick<TeamSearch, 'role' | 'hoursPerWeek'>
): ResourcingTeamQuery {
    const query: ResourcingTeamQuery = {
        from: range.from,
        to: range.to,
        mine: filters.mine ? 'true' : 'false',
        include_placeholders: filters.placeholders ? 'true' : 'false',
    };
    if (filters.type !== null) {
        query.type = filters.type;
    }
    if (filters.department !== null && filters.department.trim() !== '') {
        query.department = filters.department.trim();
    }
    if (search.role.trim() !== '') {
        query.role = search.role.trim();
    }
    const minFree = hoursToSeconds(search.hoursPerWeek);
    if (minFree !== null) {
        query.min_free_seconds = minFree;
    }
    return query;
}

export type RowState = 'match' | 'dimmed' | 'normal';

export function rowState(person: Pick<TeamPerson, 'matches'>, searchActive: boolean): RowState {
    if (!searchActive) {
        return 'normal';
    }
    return person.matches ? 'match' : 'dimmed';
}

/**
 * Order of the rows: the API sorts most free first; with an active search the matches float to the top,
 * keeping that order within matches and non-matches.
 */
export function orderPeople<T extends Pick<TeamPerson, 'matches'>>(
    people: T[],
    searchActive: boolean
): T[] {
    if (!searchActive) {
        return people;
    }
    return [...people.filter((p) => p.matches), ...people.filter((p) => !p.matches)];
}

/** Departments of the people, sorted, without empty values and duplicates (case-insensitive). */
export function departmentsOf(people: Pick<TeamPerson, 'department'>[]): string[] {
    const byKey = new Map<string, string>();
    for (const person of people) {
        const department = person.department?.trim();
        if (department && !byKey.has(department.toLowerCase())) {
            byKey.set(department.toLowerCase(), department);
        }
    }
    return [...byKey.values()].sort((a, b) => a.localeCompare(b));
}

export type UrlSearch = {
    role: string;
    hoursPerWeek: number | null;
    from: string | null;
    to: string | null;
    mine: boolean | null;
};

/**
 * Search pre-filled from the URL, e.g. from the Plan tab's "Find someone":
 * /resourcing?role=Designer&hours=15&from=2027-01-04&to=2027-02-01 (all optional; mine=true|false).
 */
export function parseUrlSearch(search: string): UrlSearch {
    const params = new URLSearchParams(search);
    const hours = params.get('hours');
    const hoursValue = hours !== null && hours !== '' ? Number(hours.replace(',', '.')) : NaN;
    const from = params.get('from');
    const to = params.get('to');
    const mine = params.get('mine');
    return {
        role: params.get('role')?.trim() ?? '',
        hoursPerWeek: Number.isFinite(hoursValue) && hoursValue >= 0 ? hoursValue : null,
        from: isDateString(from) ? from : null,
        to: isDateString(to) ? to : null,
        mine: mine === 'true' ? true : mine === 'false' ? false : null,
    };
}

export type BookingPlan = {
    total_seconds: number;
    starts_on: string;
    ends_on: string;
    weeks: string[];
    secondsPerWeek: number;
};

/** A booking of hours per week for a number of weeks, starting in the week of `monday`. */
export function bookingPlan(monday: string, hoursPerWeek: number, weeks: number): BookingPlan {
    const start = mondayOf(monday);
    const weekTotal = Math.max(1, Math.floor(weeks));
    const secondsPerWeek = hoursToSeconds(hoursPerWeek) ?? 0;
    const weekKeys = Array.from({ length: weekTotal }, (_, i) => addWeeks(start, i));
    return {
        total_seconds: secondsPerWeek * weekTotal,
        starts_on: start,
        ends_on: sundayOf(weekKeys[weekKeys.length - 1] ?? start),
        weeks: weekKeys,
        secondsPerWeek,
    };
}

/**
 * Cells for a booking onto an existing line of the person: the booked hours are added to what is already planned
 * in each week (at most 168 hours per week, the API limit).
 */
export function bookingCells(
    line: Pick<PlanLine, 'id' | 'weeks'>,
    plan: BookingPlan
): { allocation_id: string; week_start: string; seconds: number }[] {
    const existing = new Map(line.weeks.map((week) => [week.week_start, week.seconds]));
    return plan.weeks.map((week) => ({
        allocation_id: line.id,
        week_start: week,
        seconds: Math.min(604800, (existing.get(week) ?? 0) + plan.secondsPerWeek),
    }));
}

/** Short label of a week (e.g. "Jan 4"). */
export function weekLabel(monday: string): string {
    return parseDay(monday).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    });
}
