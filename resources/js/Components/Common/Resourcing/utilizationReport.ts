/**
 * Pure logic behind the utilization report (/reporting/utilization): month ranges, cell values and colours,
 * KPI aggregation, formatting, grouping and the sparkline. No Vue or API imports here (types only), so it
 * stays unit-testable.
 */
import type {
    MemberEmploymentType,
    UtilizationMonth,
    UtilizationPerson,
    UtilizationReport,
    UtilizationReportQuery,
} from '@/packages/api/src';

/** A cell within this many points under the target is amber, further under is red (U-D10 uses the same 10). */
export const AMBER_POINTS = 10;

/** Bench flag: firm planned utilization more than this many points under the target (UtilizationService::BENCH_POINTS). */
export const BENCH_POINTS = 10;

/** Default range (U-D6): the last 3 months, the current month and the next 2 months. */
export const DEFAULT_MONTHS_BEFORE = 3;
export const DEFAULT_MONTHS_AFTER = 2;

/** The API allows `to` at most 24 months after `from`. */
export const MAX_RANGE_MONTHS = 25;

// ---------------------------------------------------------------------------------------------
// Months
// ---------------------------------------------------------------------------------------------

export type MonthRange = { from: string; to: string };
export type MonthPhase = 'past' | 'current' | 'future';

const MONTH_PATTERN = /^\d{4}-(0[1-9]|1[0-2])$/;

export function isMonthString(value: unknown): value is string {
    return typeof value === 'string' && MONTH_PATTERN.test(value);
}

/** `YYYY-MM` of a local date. */
export function monthOf(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

/** Adds (or subtracts) whole months to a `YYYY-MM` month. */
export function addMonths(month: string, months: number): string {
    const [year, monthNumber] = month.split('-').map(Number);
    const index = (year ?? 1970) * 12 + ((monthNumber ?? 1) - 1) + months;
    const newYear = Math.floor(index / 12);
    const newMonth = index - newYear * 12 + 1;
    return `${newYear}-${String(newMonth).padStart(2, '0')}`;
}

/** Number of months from `from` to `to`, both included (0 when `to` is before `from`). */
export function monthCount(from: string, to: string): number {
    const [fromYear, fromMonth] = from.split('-').map(Number);
    const [toYear, toMonth] = to.split('-').map(Number);
    const count = ((toYear ?? 0) - (fromYear ?? 0)) * 12 + ((toMonth ?? 0) - (fromMonth ?? 0)) + 1;
    return Math.max(0, count);
}

/** All months from `from` to `to`, both included. */
export function monthsBetween(from: string, to: string): string[] {
    return Array.from({ length: monthCount(from, to) }, (_, i) => addMonths(from, i));
}

export function defaultMonthRange(currentMonth: string): MonthRange {
    return {
        from: addMonths(currentMonth, -DEFAULT_MONTHS_BEFORE),
        to: addMonths(currentMonth, DEFAULT_MONTHS_AFTER),
    };
}

/** Puts `to` on or after `from` and cuts the range to what the API allows. */
export function normalizeMonthRange(from: string, to: string): MonthRange {
    if (to < from) {
        return { from, to: from };
    }
    if (monthCount(from, to) > MAX_RANGE_MONTHS) {
        return { from, to: addMonths(from, MAX_RANGE_MONTHS - 1) };
    }
    return { from, to };
}

/** Moves the range by its own length, backwards or forwards. */
export function pageMonthRange(range: MonthRange, direction: 1 | -1): MonthRange {
    const length = monthCount(range.from, range.to);
    return {
        from: addMonths(range.from, direction * length),
        to: addMonths(range.to, direction * length),
    };
}

export function monthPhase(month: string, currentMonth: string): MonthPhase {
    if (month < currentMonth) return 'past';
    if (month > currentMonth) return 'future';
    return 'current';
}

function monthDate(month: string): Date {
    const [year, monthNumber] = month.split('-').map(Number);
    return new Date(Date.UTC(year ?? 1970, (monthNumber ?? 1) - 1, 1));
}

/** "Dec 2026". */
export function monthLabel(month: string): string {
    return monthDate(month).toLocaleDateString('en-US', {
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
}

/** "December 2026". */
export function longMonthLabel(month: string): string {
    return monthDate(month).toLocaleDateString('en-US', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });
}

// ---------------------------------------------------------------------------------------------
// Formatting
// ---------------------------------------------------------------------------------------------

const MINUS = '−';

/** Hours with at most one decimal and thousands separators: "197 h", "7.5 h", "1,195 h". */
export function formatUtilizationHours(seconds: number): string {
    const hours = Math.round((Math.abs(seconds) / 3600) * 10) / 10;
    const text = hours.toLocaleString('en-US', { maximumFractionDigits: 1 });
    return `${seconds < 0 && hours !== 0 ? MINUS : ''}${text} h`;
}

/** "82%", or "–" without a value. */
export function formatPercent(percent: number | null | undefined): string {
    if (percent === null || percent === undefined) return '–';
    return `${percent}%`;
}

/** Points against the target: "+4 pts", "−12 pts", "0 pts", or "–". */
export function formatVariance(points: number | null | undefined): string {
    if (points === null || points === undefined) return '–';
    if (points === 0) return '0 pts';
    return `${points > 0 ? '+' : MINUS}${Math.abs(points)} pts`;
}

/** "+4 h tent." when there is tentative time, else null. */
export function tentativeLabel(seconds: number): string | null {
    if (seconds <= 0) return null;
    return `+${formatUtilizationHours(seconds)} tent.`;
}

export function employmentTypeLabel(type: MemberEmploymentType): string {
    switch (type) {
        case 'fte':
            return 'FTE';
        case 'freelance':
            return 'Freelance';
        case 'crew':
            return 'Crew';
        default:
            return type;
    }
}

/** Where a person's target comes from, for the hover text. */
export function targetSourceLabel(
    person: Pick<
        UtilizationPerson,
        'target' | 'target_source' | 'job_title' | 'department' | 'employment_type'
    >
): string {
    if (person.target === null) {
        return 'No target set';
    }
    switch (person.target_source) {
        case 'member':
            return `${person.target}%: own target`;
        case 'job_title':
            return `${person.target}%: default for the job title ${person.job_title ?? ''}`.trim();
        case 'department':
            return `${person.target}%: default for the department ${person.department ?? ''}`.trim();
        case 'employment_type':
            return `${person.target}%: default for ${employmentTypeLabel(person.employment_type)}`;
        default:
            return `${person.target}%`;
    }
}

// ---------------------------------------------------------------------------------------------
// Cells and colours
// ---------------------------------------------------------------------------------------------

export type UtilizationTone = 'green' | 'amber' | 'red' | 'neutral';

/**
 * ≥ target green, within `amberPoints` (the organization's utilization_amber_points, 10 by default) under amber,
 * further under red; no target or no value neutral.
 */
export function utilizationTone(
    value: number | null | undefined,
    target: number | null | undefined,
    amberPoints: number = AMBER_POINTS
): UtilizationTone {
    if (value === null || value === undefined || target === null || target === undefined) {
        return 'neutral';
    }
    if (value >= target) return 'green';
    if (value >= target - amberPoints) return 'amber';
    return 'red';
}

/** Cell backgrounds. Future (planned) cells use the lighter variant. */
export const TONE_CELL_CLASS: Record<UtilizationTone, string> = {
    green: 'bg-green-500/25 text-text-primary',
    amber: 'bg-amber-500/25 text-text-primary',
    red: 'bg-red-500/25 text-text-primary',
    neutral: 'bg-tertiary text-text-primary',
};

export const TONE_CELL_LIGHT_CLASS: Record<UtilizationTone, string> = {
    green: 'bg-green-500/10 text-text-secondary',
    amber: 'bg-amber-500/10 text-text-secondary',
    red: 'bg-red-500/10 text-text-secondary',
    neutral: 'bg-secondary text-text-secondary',
};

export const TONE_TEXT_CLASS: Record<UtilizationTone, string> = {
    green: 'text-green-500',
    amber: 'text-amber-500',
    red: 'text-red-500',
    neutral: 'text-text-secondary',
};

/** The larger of two values, ignoring nulls; null when both are null. */
export function maxOrNull(
    a: number | null | undefined,
    b: number | null | undefined
): number | null {
    if (a === null || a === undefined) return b ?? null;
    if (b === null || b === undefined) return a;
    return Math.max(a, b);
}

/**
 * A8: the utilization that counts so far: against the capacity to date in the current month (working days up to
 * and including today), the utilization in past months (both are equal there). Falls back to the full-month figure
 * when the API sends no figure to date.
 */
export function utilizationToDate(
    month: Pick<UtilizationMonth, 'utilization' | 'utilization_to_date'> | undefined
): number | null {
    if (!month) return null;
    return month.utilization_to_date !== undefined ? month.utilization_to_date : month.utilization;
}

/** A8: explanation of the utilization figures, for the InfoTips of the KPI and the table. */
export const UTILIZATION_DEFINITION =
    "Billable hours ÷ available hours (weekly capacity spread over working days, minus leave and holidays). Breaks and internal work don't count. This month shows two figures: so far (against capacity to date) and full month.";

/** A8: how cells are coloured, appended to the definition where colours are shown. */
export const UTILIZATION_COLOUR_NOTE =
    'Colours compare with the target; this month is coloured by the figure so far.';

export type CellView = {
    /** Main number: actual utilization (past), utilization to date (current) or planned utilization (future). */
    main: number | null;
    /** A8: utilization against the capacity of the whole month, current month only. */
    fullMonth: number | null;
    /** Planned utilization, shown as a second line in the current month. */
    planned: number | null;
    /** The main number is a plan (future month): lighter style. */
    isPlanned: boolean;
    tone: UtilizationTone;
    tentative: string | null;
    flags: string[];
};

/**
 * What a month cell shows. Past months: actual. Future months: planned (lighter). The current month shows the
 * utilization to date (against the capacity up to today) with the plan below it; A8: it is coloured by the figure
 * to date, and the full-month figure is kept for the hint.
 */
export function cellView(
    month: UtilizationMonth | undefined,
    phase: MonthPhase,
    target: number | null,
    amberPoints: number = AMBER_POINTS
): CellView {
    if (!month) {
        return {
            main: null,
            fullMonth: null,
            planned: null,
            isPlanned: phase === 'future',
            tone: 'neutral',
            tentative: null,
            flags: [],
        };
    }
    const tentative = tentativeLabel(month.planned_tentative_seconds);
    if (phase === 'future') {
        return {
            main: month.planned_utilization,
            fullMonth: null,
            planned: null,
            isPlanned: true,
            tone: utilizationTone(month.planned_utilization, target, amberPoints),
            tentative,
            flags: month.flags,
        };
    }
    if (phase === 'past') {
        return {
            main: month.utilization,
            fullMonth: null,
            planned: null,
            isPlanned: false,
            tone: utilizationTone(month.utilization, target, amberPoints),
            tentative,
            flags: month.flags,
        };
    }
    const toDate = utilizationToDate(month);
    return {
        main: toDate,
        fullMonth: month.utilization,
        planned: month.planned_utilization,
        isPlanned: false,
        tone: utilizationTone(toDate, target, amberPoints),
        tentative,
        flags: month.flags,
    };
}

/** A8: "62% to date · 41% of full month" for the current month, else the main figure. */
export function cellSummary(view: CellView): string {
    if (view.isPlanned) return `Planned ${formatPercent(view.main)}`;
    if (view.fullMonth === null) return `Utilized ${formatPercent(view.main)}`;
    return `Utilized ${formatPercent(view.main)} to date · ${formatPercent(view.fullMonth)} of full month`;
}

export function cellClass(view: CellView): string {
    return view.isPlanned ? TONE_CELL_LIGHT_CLASS[view.tone] : TONE_CELL_CLASS[view.tone];
}

// ---------------------------------------------------------------------------------------------
// Flags
// ---------------------------------------------------------------------------------------------

export type UtilizationFlag =
    'under_target' | 'over_capacity' | 'off_plan' | 'bench' | 'cap_near' | 'cap_over';

export const FLAG_ORDER: UtilizationFlag[] = [
    'cap_over',
    'over_capacity',
    'under_target',
    'bench',
    'cap_near',
    'off_plan',
];

export const FLAG_META: Record<
    UtilizationFlag,
    { label: string; description: string; tone: UtilizationTone }
> = {
    under_target: {
        label: 'Under target',
        description: `Completed month, more than ${AMBER_POINTS} points under target.`,
        tone: 'red',
    },
    over_capacity: {
        label: 'Over capacity',
        description: 'Tracked more hours than the capacity of the month',
        tone: 'red',
    },
    off_plan: {
        label: 'Off plan',
        description: 'More than 20% of the tracked time is on projects without a plan line',
        tone: 'amber',
    },
    bench: {
        label: 'Bench',
        description: `Firm planned billable time more than ${BENCH_POINTS} points under the target`,
        tone: 'amber',
    },
    cap_near: {
        label: 'Cap near',
        description: '90% or more of the contract cap used or planned',
        tone: 'amber',
    },
    cap_over: {
        label: 'Cap over',
        description: 'More than the contract cap used or planned',
        tone: 'red',
    },
};

/**
 * A8: the hint of a flag. "Under target" uses the organization's amber band (utilization_amber_points), like the
 * API that sets it.
 */
export function flagDescription(flag: UtilizationFlag, amberPoints: number = AMBER_POINTS): string {
    if (flag === 'under_target') {
        return `Completed month, more than ${amberPoints} points under target.`;
    }
    return FLAG_META[flag].description;
}

export function isKnownFlag(flag: string): flag is UtilizationFlag {
    return Object.prototype.hasOwnProperty.call(FLAG_META, flag);
}

/** Known flags in a stable order (most serious first); unknown flags are dropped. */
export function sortedFlags(flags: string[]): UtilizationFlag[] {
    const known = new Set(flags.filter(isKnownFlag));
    return FLAG_ORDER.filter((flag) => known.has(flag));
}

// ---------------------------------------------------------------------------------------------
// Grouping, empty states
// ---------------------------------------------------------------------------------------------

export type DepartmentGroup = {
    key: string;
    label: string;
    people: UtilizationPerson[];
};

/**
 * People grouped by department in the order the API returns them (department, nulls last, then name). Departments
 * are compared case-insensitively.
 */
export function groupByDepartment(people: UtilizationPerson[]): DepartmentGroup[] {
    const groups: DepartmentGroup[] = [];
    const byKey = new Map<string, DepartmentGroup>();
    for (const person of people) {
        const department = person.department?.trim() || null;
        const key = department === null ? '' : department.toLowerCase();
        let group = byKey.get(key);
        if (!group) {
            group = { key, label: department ?? 'No department', people: [] };
            byKey.set(key, group);
            groups.push(group);
        }
        group.people.push(person);
    }
    const withoutDepartment = groups.filter((group) => group.key === '');
    return [...groups.filter((group) => group.key !== ''), ...withoutDepartment];
}

export function hasAnyTarget(people: Pick<UtilizationPerson, 'target'>[]): boolean {
    return people.some((person) => person.target !== null);
}

export function hasAnyCapacity(people: UtilizationPerson[]): boolean {
    return people.some((person) =>
        Object.values(person.months ?? {}).some((month) => month.capacity_seconds > 0)
    );
}

// ---------------------------------------------------------------------------------------------
// KPIs
// ---------------------------------------------------------------------------------------------

/** Σ target seconds ÷ Σ capacity of the people with a target and capacity in the month, in percent. */
export function blendedTarget(people: UtilizationPerson[], month: string): number | null {
    let targetSeconds = 0;
    let capacitySeconds = 0;
    for (const person of people) {
        const figures = person.months?.[month];
        if (!figures || person.target === null || figures.target_seconds === null) continue;
        if (figures.capacity_seconds <= 0) continue;
        targetSeconds += figures.target_seconds;
        capacitySeconds += figures.capacity_seconds;
    }
    if (capacitySeconds === 0) return null;
    return Math.round((targetSeconds / capacitySeconds) * 100);
}

export type UtilizationKpis = {
    month: string;
    phase: MonthPhase;
    /** Team utilization: actual (past), to date (current) or planned (future). */
    utilization: number | null;
    /** A8: team utilization against the capacity of the whole month (current month only). */
    fullMonthUtilization: number | null;
    /** Planned team utilization (current month only, as a second figure). */
    plannedUtilization: number | null;
    blendedTarget: number | null;
    tone: UtilizationTone;
    /** Billable hours: actual, or planned in future months. */
    billableSeconds: number;
    /** Internal hours: actual, or planned in future months. */
    internalSeconds: number;
    peopleWithTarget: number;
    peopleUnderTarget: number;
    /** People with the bench flag in the month after `month`, null when that month is not in the report. */
    benchNextMonth: number | null;
    nextMonth: string;
};

/**
 * KPI figures of one month of the report. "Under target" counts the people with a target whose utilization
 * (to date in the current month, planned utilization in future months) is below it by any amount.
 */
export function utilizationKpis(
    report: UtilizationReport,
    month: string,
    amberPoints: number = AMBER_POINTS
): UtilizationKpis {
    const phase = monthPhase(month, report.current_month);
    const totals = report.totals[month];
    const isFuture = phase === 'future';
    const utilization = totals
        ? isFuture
            ? totals.planned_utilization
            : utilizationToDate(totals)
        : null;
    const target = blendedTarget(report.people, month);

    let peopleWithTarget = 0;
    let peopleUnderTarget = 0;
    for (const person of report.people) {
        const figures = person.months?.[month];
        if (!figures || person.target === null || figures.capacity_seconds <= 0) continue;
        peopleWithTarget++;
        const value = isFuture ? figures.planned_utilization : utilizationToDate(figures);
        if (value !== null && value < person.target) {
            peopleUnderTarget++;
        }
    }

    const nextMonth = addMonths(month, 1);
    const benchNextMonth = report.months.includes(nextMonth)
        ? report.people.filter((person) => person.months?.[nextMonth]?.flags.includes('bench'))
              .length
        : null;

    return {
        month,
        phase,
        utilization,
        fullMonthUtilization: phase === 'current' ? (totals?.utilization ?? null) : null,
        plannedUtilization: phase === 'current' ? (totals?.planned_utilization ?? null) : null,
        blendedTarget: target,
        // A8: the current month is coloured by the figure to date, like the cells
        tone: utilizationTone(utilization, target, amberPoints),
        billableSeconds: totals
            ? isFuture
                ? totals.planned_billable_seconds
                : totals.actual_billable_seconds
            : 0,
        internalSeconds: totals
            ? isFuture
                ? totals.planned_internal_seconds
                : totals.actual_internal_seconds
            : 0,
        peopleWithTarget,
        peopleUnderTarget,
        benchNextMonth,
        nextMonth,
    };
}

/** The month the KPI row shows by default: the current month, else the last month of the range before it. */
export function defaultKpiMonth(months: string[], currentMonth: string): string | null {
    if (months.includes(currentMonth)) return currentMonth;
    const before = months.filter((month) => month < currentMonth);
    if (before.length > 0) return before[before.length - 1] ?? null;
    return months[0] ?? null;
}

// ---------------------------------------------------------------------------------------------
// Totals row
// ---------------------------------------------------------------------------------------------

/** The totals cell of a month, coloured against the blended target of the people shown. */
export function totalsCellView(
    report: UtilizationReport,
    month: string,
    amberPoints: number = AMBER_POINTS
): CellView {
    return cellView(
        report.totals[month],
        monthPhase(month, report.current_month),
        blendedTarget(report.people, month),
        amberPoints
    );
}

// ---------------------------------------------------------------------------------------------
// Contract cap
// ---------------------------------------------------------------------------------------------

export type CapUsage = {
    month: string;
    usedSeconds: number;
    capSeconds: number;
    /** Used in percent of the cap, null for a cap of 0. */
    percent: number | null;
    /** Bar width, 0–100. */
    barPercent: number;
    tone: UtilizationTone;
    label: string;
};

/**
 * Contract cap usage for the bar in the sticky column: the current month, or the last month of the range when the
 * current month is not in it. Month caps show that month, contract caps the cumulative amount to its end.
 */
export function contractCapUsage(
    person: UtilizationPerson,
    months: string[],
    currentMonth: string
): CapUsage | null {
    if (!person.contract_cap) return null;
    const month = months.includes(currentMonth)
        ? currentMonth
        : (months.filter((m) => m <= currentMonth).pop() ?? months[0]);
    if (!month) return null;
    const used = person.months?.[month]?.contract_cap_used_seconds ?? 0;
    const cap = person.contract_cap.seconds;
    const percent = cap > 0 ? Math.round((used / cap) * 100) : null;
    const tone: UtilizationTone =
        percent === null
            ? used > 0
                ? 'red'
                : 'neutral'
            : percent > 100
              ? 'red'
              : percent >= 90
                ? 'amber'
                : 'green';
    const period = person.contract_cap.period === 'month' ? 'this month' : 'of the contract';
    return {
        month,
        usedSeconds: used,
        capSeconds: cap,
        percent,
        barPercent: percent === null ? (used > 0 ? 100 : 0) : Math.min(100, Math.max(0, percent)),
        tone,
        label: `${formatUtilizationHours(used)} of ${formatUtilizationHours(cap)} cap ${person.contract_cap.period === 'month' ? `in ${monthLabel(month)}` : period}`,
    };
}

export const TONE_BAR_CLASS: Record<UtilizationTone, string> = {
    green: 'bg-green-500',
    amber: 'bg-amber-500',
    red: 'bg-red-500',
    neutral: 'bg-text-tertiary',
};

// ---------------------------------------------------------------------------------------------
// Sparkline
// ---------------------------------------------------------------------------------------------

export type Sparkline = {
    /** SVG polyline segments (a gap where a month has no value). */
    segments: string[];
    /** Dots of the single points that are not part of a segment. */
    dots: { x: number; y: number }[];
    /** y of the target line, null without target. */
    targetY: number | null;
    width: number;
    height: number;
};

/** The value a month contributes to the trend: actual for past months, to date for the current one, planned for future ones. */
export function trendValues(
    person: UtilizationPerson,
    months: string[],
    currentMonth: string
): (number | null)[] {
    return months.map((month) => {
        const figures = person.months?.[month];
        if (!figures) return null;
        const phase = monthPhase(month, currentMonth);
        if (phase === 'future') return figures.planned_utilization;
        return phase === 'current' ? utilizationToDate(figures) : figures.utilization;
    });
}

/**
 * Points of a small utilization trend line. The y scale runs from 0 to the larger of 100, the target and the highest
 * value, so 100% is always visible. Null values break the line.
 */
export function sparkline(
    values: (number | null)[],
    target: number | null,
    width = 64,
    height = 18,
    padding = 2
): Sparkline {
    const max = Math.max(100, target ?? 0, ...values.map((value) => value ?? 0));
    const innerHeight = height - padding * 2;
    const step = values.length > 1 ? (width - padding * 2) / (values.length - 1) : 0;
    const x = (index: number) =>
        Math.round((values.length > 1 ? padding + index * step : width / 2) * 10) / 10;
    const y = (value: number) =>
        Math.round((padding + innerHeight - (value / max) * innerHeight) * 10) / 10;

    const segments: string[] = [];
    const dots: { x: number; y: number }[] = [];
    let current: { x: number; y: number }[] = [];
    const flush = () => {
        if (current.length > 1) {
            segments.push(current.map((point) => `${point.x},${point.y}`).join(' '));
        } else if (current.length === 1 && current[0]) {
            dots.push(current[0]);
        }
        current = [];
    };
    values.forEach((value, index) => {
        if (value === null) {
            flush();
            return;
        }
        current.push({ x: x(index), y: y(value) });
    });
    flush();

    return { segments, dots, targetY: target === null ? null : y(target), width, height };
}

// ---------------------------------------------------------------------------------------------
// Query
// ---------------------------------------------------------------------------------------------

export type UtilizationFilters = {
    department: string | null;
    type: MemberEmploymentType | null;
    placeholders: boolean;
};

/**
 * The query of GET /utilization. With `ownMemberId` (employees with only `utilization:view:own`) the report is
 * restricted to that member and the other filters are left out.
 */
export function buildUtilizationQuery(
    range: MonthRange,
    filters: UtilizationFilters,
    ownMemberId: string | null
): UtilizationReportQuery {
    if (ownMemberId !== null) {
        return { from: range.from, to: range.to, member_id: ownMemberId };
    }
    const query: UtilizationReportQuery = {
        from: range.from,
        to: range.to,
        include_placeholders: filters.placeholders ? 'true' : 'false',
    };
    if (filters.department) query.department = filters.department;
    if (filters.type) query.type = filters.type;
    return query;
}

// ---------------------------------------------------------------------------------------------
// Side panel
// ---------------------------------------------------------------------------------------------

export type FigureRow = { key: string; label: string; value: string };

/** The month figures of the side panel, in hours and percent. A8: the current month adds the figures to date. */
export function figureRows(figures: UtilizationMonth, phase: MonthPhase = 'past'): FigureRow[] {
    const toDate: FigureRow[] =
        phase === 'current'
            ? [
                  {
                      key: 'capacity_to_date',
                      label: 'Capacity to date',
                      value: formatUtilizationHours(
                          figures.capacity_to_date_seconds ?? figures.capacity_seconds
                      ),
                  },
                  {
                      key: 'utilization_to_date',
                      label: 'Utilization to date',
                      value: formatPercent(utilizationToDate(figures)),
                  },
                  {
                      key: 'variance_to_date',
                      label: 'Variance to date',
                      value: formatVariance(
                          figures.variance_to_date !== undefined
                              ? figures.variance_to_date
                              : figures.variance
                      ),
                  },
              ]
            : [];
    return [
        {
            key: 'capacity',
            label: phase === 'current' ? 'Capacity (full month)' : 'Capacity',
            value: formatUtilizationHours(figures.capacity_seconds),
        },
        {
            key: 'target',
            label: 'Target',
            value:
                figures.target_seconds === null
                    ? '–'
                    : formatUtilizationHours(figures.target_seconds),
        },
        {
            key: 'planned_billable',
            label: 'Planned billable',
            value: formatUtilizationHours(figures.planned_billable_seconds),
        },
        {
            key: 'planned_internal',
            label: 'Planned internal',
            value: formatUtilizationHours(figures.planned_internal_seconds),
        },
        {
            key: 'planned_tentative',
            label: 'Planned tentative',
            value: formatUtilizationHours(figures.planned_tentative_seconds),
        },
        {
            key: 'actual_billable',
            label: 'Actual billable',
            value: formatUtilizationHours(figures.actual_billable_seconds),
        },
        {
            key: 'actual_non_billable',
            label: 'Actual non-billable',
            value: formatUtilizationHours(figures.actual_non_billable_seconds),
        },
        {
            key: 'actual_internal',
            label: 'Actual internal',
            value: formatUtilizationHours(figures.actual_internal_seconds),
        },
        ...toDate,
        {
            key: 'utilization',
            label: phase === 'current' ? 'Utilization (full month)' : 'Utilization',
            value: formatPercent(figures.utilization),
        },
        {
            key: 'planned_utilization',
            label: 'Planned utilization',
            value: formatPercent(figures.planned_utilization),
        },
        {
            key: 'variance',
            label: phase === 'current' ? 'Variance (full month)' : 'Variance to target',
            value: formatVariance(figures.variance),
        },
    ];
}

/** Tracked seconds of a project in the month, all categories. */
export function projectActualSeconds(project: {
    actual_billable_seconds: number;
    actual_non_billable_seconds: number;
    actual_internal_seconds: number;
}): number {
    return (
        project.actual_billable_seconds +
        project.actual_non_billable_seconds +
        project.actual_internal_seconds
    );
}
