/**
 * Pure logic behind the Tracking tab: hour and percent formatting, KPI cards, variance and status colours,
 * fix-button labels, the mapping of a suggested fix to an API call, and the weekly chart option.
 * No Vue or API imports here (types only), so it stays unit-testable.
 */
import type {
    CreateAllocationBody,
    PlanCell,
    PlanLine,
    PlanTrackingAttentionItem,
    PlanTrackingAttentionType,
    PlanTrackingCompare,
    PlanTrackingKpis,
    PlanTrackingMoney,
    PlanTrackingPerson,
    PlanTrackingPersonStatus,
    PlanTrackingWeek,
    StretchAllocationBody,
} from '@/packages/api/src';
import { addWeeks, findSomeoneQueryString } from './planGrid';

/** Same thresholds as the §6 status rules: under 85% is behind, over 115% is ahead (in percent). */
export const BEHIND_PERCENT = 85;
export const AHEAD_PERCENT = 115;

export const COMPARE_OPTIONS: { value: PlanTrackingCompare; label: string }[] = [
    { value: 'latest', label: 'Latest version' },
    { value: 'baseline', label: 'Baseline' },
    { value: 'live', label: 'Live plan' },
];

// ---------------------------------------------------------------------------------------------
// Formatting
// ---------------------------------------------------------------------------------------------

const MINUS = '−';

/** Hours with at most one decimal and thousands separators: "197 h", "7.5 h", "1,195 h", "−5 h". */
export function formatTrackingHours(seconds: number): string {
    const hours = Math.round((Math.abs(seconds) / 3600) * 10) / 10;
    const text = hours.toLocaleString('en-US', { maximumFractionDigits: 1 });
    return `${seconds < 0 && hours !== 0 ? MINUS : ''}${text} h`;
}

/** A difference with its sign: "+12 h", "−11 h", "0 h". */
export function formatSignedHours(seconds: number): string {
    const text = formatTrackingHours(Math.abs(seconds));
    if (text === '0 h') return text;
    return `${seconds > 0 ? '+' : MINUS}${text}`;
}

/** Whole percent of `part` in `whole`, null when the whole is 0. */
export function percentOf(part: number, whole: number): number | null {
    if (!whole) return null;
    return Math.round((part / whole) * 100);
}

/** Actual against plan as a signed percent: +20 means 20% more than planned. Null without a plan. */
export function variancePercent(actual: number, planned: number): number | null {
    if (!planned) return null;
    return Math.round(((actual - planned) / planned) * 100);
}

export function formatSignedPercent(percent: number): string {
    if (percent === 0) return '0%';
    return `${percent > 0 ? '+' : MINUS}${Math.abs(percent)}%`;
}

/** "Dec 7" for a monday `YYYY-MM-DD`, without depending on the local timezone. */
export function shortWeekLabel(week: string): string {
    const [year, month, day] = week.slice(0, 10).split('-').map(Number);
    const date = new Date(Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1));
    return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
}

// ---------------------------------------------------------------------------------------------
// Variance and status colours
// ---------------------------------------------------------------------------------------------

export type VarianceTone = 'over' | 'under' | 'neutral';

/**
 * How far actual is from plan: `over` above 115% (or time without any plan), `under` below 85%,
 * otherwise `neutral`. Nothing planned and nothing logged is neutral.
 */
export function varianceTone(actual: number, planned: number): VarianceTone {
    if (planned <= 0) return actual > 0 ? 'over' : 'neutral';
    // Whole-number math, so 115% of 100 is not 114.99…
    if (actual * 100 > planned * AHEAD_PERCENT) return 'over';
    if (actual * 100 < planned * BEHIND_PERCENT) return 'under';
    return 'neutral';
}

export const VARIANCE_TONE_CLASS: Record<VarianceTone, string> = {
    over: 'text-amber-500',
    under: 'text-red-500',
    neutral: 'text-text-secondary',
};

export type TrackingTone = 'green' | 'amber' | 'red' | 'grey';

export const STATUS_LABELS: Record<PlanTrackingPersonStatus, string> = {
    not_started: 'Not started',
    over_budget: 'Over budget',
    behind: 'Behind',
    ahead: 'Ahead',
    on_track: 'On track',
    unplanned: 'Not on plan',
};

export const STATUS_TONES: Record<PlanTrackingPersonStatus, TrackingTone> = {
    not_started: 'grey',
    over_budget: 'red',
    behind: 'red',
    ahead: 'amber',
    on_track: 'green',
    unplanned: 'amber',
};

export const TONE_DOT_CLASS: Record<TrackingTone, string> = {
    green: 'bg-green-500',
    amber: 'bg-amber-500',
    red: 'bg-red-500',
    grey: 'bg-text-tertiary',
};

export const TONE_TEXT_CLASS: Record<TrackingTone, string> = {
    green: 'text-green-500',
    amber: 'text-amber-500',
    red: 'text-red-500',
    grey: 'text-text-secondary',
};

export const TONE_CHIP_CLASS: Record<TrackingTone, string> = {
    green: 'bg-green-500/15 text-green-500',
    amber: 'bg-amber-500/15 text-amber-500',
    red: 'bg-red-500/15 text-red-500',
    grey: 'bg-secondary text-text-secondary',
};

export const ATTENTION_LABELS: Record<PlanTrackingAttentionType, string> = {
    over_capacity: 'Over capacity',
    unplanned_time: 'Not on plan',
    under_burn: 'Under pace',
    past_end: 'After the end',
    unassigned_role: 'No one assigned',
    leave_conflict: 'On leave',
};

export const ATTENTION_TONES: Record<PlanTrackingAttentionType, TrackingTone> = {
    over_capacity: 'red',
    unplanned_time: 'amber',
    under_burn: 'grey',
    past_end: 'amber',
    unassigned_role: 'red',
    leave_conflict: 'red',
};

/** "No approved version yet, comparing with the live plan" when the asked comparison fell back. */
export function compareNotice(compare: PlanTrackingCompare, comparedTo: PlanTrackingCompare) {
    if (compare === comparedTo) return null;
    if (comparedTo === 'live') {
        return compare === 'baseline'
            ? 'No baseline yet, comparing with the live plan'
            : 'No approved version yet, comparing with the live plan';
    }
    return null;
}

/** "On track · 2 things need attention" → the status part (coloured) and the rest. */
export function splitSentence(sentence: string): { status: string; rest: string | null } {
    const index = sentence.indexOf(' · ');
    if (index < 0) return { status: sentence, rest: null };
    return { status: sentence.slice(0, index), rest: sentence.slice(index + 3) };
}

// ---------------------------------------------------------------------------------------------
// KPI cards
// ---------------------------------------------------------------------------------------------

export interface KpiCard {
    key: string;
    title: string;
    value: string;
    sub: string;
    tone: TrackingTone;
}

export function kpiCards(kpis: PlanTrackingKpis): KpiCard[] {
    const total = kpis.total_plan_seconds;
    const actualVariance = variancePercent(kpis.actual_to_date_seconds, kpis.plan_to_date_seconds);
    const actualTone = varianceTone(kpis.actual_to_date_seconds, kpis.plan_to_date_seconds);
    const finishDelta = kpis.projected_finish_seconds - total;
    const remaining = kpis.remaining_seconds;

    let actualSub: string;
    if (actualVariance !== null) {
        actualSub = `${formatSignedPercent(actualVariance)} vs plan to date`;
    } else {
        actualSub = kpis.actual_to_date_seconds > 0 ? 'nothing planned yet' : 'no time logged yet';
    }

    let finishSub: string;
    if (Math.abs(finishDelta) < 60) {
        finishSub = `on the ${formatTrackingHours(total)} plan`;
    } else if (finishDelta > 0) {
        finishSub = `${formatTrackingHours(finishDelta)} over the ${formatTrackingHours(total)} plan`;
    } else {
        finishSub = `${formatTrackingHours(-finishDelta)} under the ${formatTrackingHours(total)} plan`;
    }

    const usedPercent = percentOf(kpis.actual_to_date_seconds, total);
    return [
        {
            key: 'plan_to_date',
            title: 'Plan to date',
            value: formatTrackingHours(kpis.plan_to_date_seconds),
            sub: `of ${formatTrackingHours(total)} in the plan`,
            tone: 'grey',
        },
        {
            key: 'actual_to_date',
            title: 'Actual to date',
            value: formatTrackingHours(kpis.actual_to_date_seconds),
            sub: actualSub,
            tone: actualTone === 'over' ? 'amber' : actualTone === 'under' ? 'red' : 'grey',
        },
        {
            key: 'projected_finish',
            title: 'Projected finish',
            value: formatTrackingHours(kpis.projected_finish_seconds),
            sub: finishSub,
            tone: finishDelta >= 60 ? 'amber' : 'grey',
        },
        {
            key: 'remaining',
            title: 'Remaining',
            value: formatTrackingHours(remaining),
            sub:
                remaining < 0
                    ? 'over the plan'
                    : usedPercent !== null
                      ? `${usedPercent}% of the plan used`
                      : 'nothing planned yet',
            tone: remaining < 0 ? 'red' : 'grey',
        },
    ];
}

export interface MoneyKpiCard {
    key: string;
    title: string;
    cents: number;
    sub: { label: string; cents: number } | null;
    percent: number | null;
}

/** Billable, cost and margin to date, each with the planned figure (whole plan) as the sub line. */
export function moneyKpiCards(money: PlanTrackingMoney): MoneyKpiCard[] {
    return [
        {
            key: 'billable',
            title: 'Billable to date',
            cents: money.actual_billable,
            sub: { label: 'plan to date', cents: money.planned_billable_to_date },
            percent: null,
        },
        {
            key: 'cost',
            title: 'Cost to date',
            cents: money.actual_cost,
            sub: { label: 'plan to date', cents: money.planned_cost_to_date },
            percent: null,
        },
        {
            key: 'margin',
            title: 'Margin to date',
            cents: money.margin,
            sub: { label: 'plan', cents: money.planned_margin },
            percent: percentOf(money.margin, money.actual_billable),
        },
    ];
}

// ---------------------------------------------------------------------------------------------
// Fixes
// ---------------------------------------------------------------------------------------------

/** What a fix button does. `null` when the params are not usable (the button is then hidden). */
export type PlanFixCall =
    | { kind: 'upsert_cells'; projectId: string; body: { cells: PlanCell[] } }
    | { kind: 'stretch'; allocationId: string; body: StretchAllocationBody }
    | { kind: 'create_allocation'; projectId: string; body: CreateAllocationBody }
    | { kind: 'open_plan'; allocationId: string }
    | { kind: 'find_someone'; query: string };

function isString(value: unknown): value is string {
    return typeof value === 'string' && value.length > 0;
}

function isCell(value: unknown): value is PlanCell {
    if (!value || typeof value !== 'object') return false;
    const cell = value as Record<string, unknown>;
    return (
        isString(cell.allocation_id) &&
        isString(cell.week_start) &&
        typeof cell.seconds === 'number' &&
        cell.seconds >= 0
    );
}

function cellsOf(item: PlanTrackingAttentionItem): PlanCell[] | null {
    const cells = item.fix.params.cells;
    if (!Array.isArray(cells) || cells.length === 0 || !cells.every(isCell)) return null;
    return cells.map((cell) => ({
        allocation_id: cell.allocation_id,
        week_start: cell.week_start,
        seconds: cell.seconds,
    }));
}

/** Maps a suggested fix to the call that applies it. `fix.params` is the request body; ids come from the item. */
export function planFixCall(
    item: PlanTrackingAttentionItem,
    projectId: string
): PlanFixCall | null {
    const params = item.fix.params;
    switch (item.fix.action) {
        case 'upsert_cells': {
            const cells = cellsOf(item);
            return cells ? { kind: 'upsert_cells', projectId, body: { cells } } : null;
        }
        case 'stretch': {
            if (!item.allocation_id || !isString(params.ends_on)) return null;
            const body: StretchAllocationBody = { ends_on: params.ends_on };
            if (isString(params.starts_on)) body.starts_on = params.starts_on;
            return { kind: 'stretch', allocationId: item.allocation_id, body };
        }
        case 'create_allocation': {
            const memberId = isString(params.member_id) ? params.member_id : item.member_id;
            if (!memberId) return null;
            const body: CreateAllocationBody = { member_id: memberId };
            if (typeof params.total_seconds === 'number') body.total_seconds = params.total_seconds;
            if (isString(params.starts_on)) body.starts_on = params.starts_on;
            if (isString(params.ends_on)) body.ends_on = params.ends_on;
            return { kind: 'create_allocation', projectId, body };
        }
        case 'open_row_menu': {
            const allocationId = isString(params.allocation_id)
                ? params.allocation_id
                : item.allocation_id;
            return allocationId ? { kind: 'open_plan', allocationId } : null;
        }
        case 'find_someone':
            return {
                kind: 'find_someone',
                query: findSomeoneQueryString({
                    role: isString(params.role_label) ? params.role_label : item.role_label,
                    from: isString(params.from) ? params.from : (item.weeks[0] ?? null),
                    to: isString(params.to) ? params.to : null,
                }),
            };
    }
    return null;
}

/**
 * The hours an `upsert_cells` fix moves, and where to: compares the new absolute cell values with the line's
 * current weeks. Null without the line (the plan is not loaded) or when nothing increases.
 */
export function movedHours(
    cells: PlanCell[],
    line: Pick<PlanLine, 'weeks'> | null | undefined
): { seconds: number; targets: string[]; sources: string[] } | null {
    if (!line) return null;
    const current = new Map(line.weeks.map((week) => [week.week_start, week.seconds]));
    let seconds = 0;
    const targets: string[] = [];
    const sources: string[] = [];
    for (const cell of cells) {
        const delta = cell.seconds - (current.get(cell.week_start) ?? 0);
        if (delta > 0) {
            seconds += delta;
            targets.push(cell.week_start);
        } else if (delta < 0) {
            sources.push(cell.week_start);
        }
    }
    if (seconds <= 0) return null;
    return { seconds, targets: targets.sort(), sources: sources.sort() };
}

function compactHours(seconds: number): string {
    return formatTrackingHours(seconds).replace(' h', 'h');
}

/**
 * The label of the fix button: "Move 6h to next week", "Fit to end date", "Add to plan", "Find someone",
 * "Open in plan". `line` (the live plan line, when loaded) lets a move say how many hours and where to.
 */
export function fixLabel(
    item: PlanTrackingAttentionItem,
    line?: Pick<PlanLine, 'weeks'> | null
): string {
    switch (item.fix.action) {
        case 'upsert_cells': {
            const cells = cellsOf(item) ?? [];
            const moved = movedHours(cells, line);
            if (!moved) {
                return item.type === 'over_capacity'
                    ? 'Move excess to a free week'
                    : 'Move to the next week';
            }
            const hours = compactHours(moved.seconds);
            if (moved.targets.length === 1) {
                const target = moved.targets[0]!;
                const lastSource = moved.sources[moved.sources.length - 1];
                if (lastSource && addWeeks(lastSource, 1) === target) {
                    return `Move ${hours} to next week`;
                }
                return `Move ${hours} to week of ${shortWeekLabel(target)}`;
            }
            return `Move ${hours} to later weeks`;
        }
        case 'stretch':
            return 'Fit to end date';
        case 'create_allocation':
            return 'Add to plan';
        case 'find_someone':
            return 'Find someone';
        case 'open_row_menu':
            return 'Open in plan';
    }
    return 'Fix';
}

export const FIX_SUCCESS_MESSAGES: Record<
    'upsert_cells' | 'stretch' | 'create_allocation',
    string
> = {
    upsert_cells: 'Hours moved in the plan',
    stretch: 'Line fitted to the end date',
    create_allocation: 'Added to the plan',
};

/** A stable key per attention item, for per-button pending state. */
export function attentionKey(item: PlanTrackingAttentionItem): string {
    return `${item.type}:${item.allocation_id ?? item.member_id ?? item.role_label ?? ''}`;
}

/** Who the item is about: the person, else the role. */
export function attentionSubject(item: PlanTrackingAttentionItem): string {
    return item.member_name ?? item.role_label ?? 'Someone';
}

// ---------------------------------------------------------------------------------------------
// People table
// ---------------------------------------------------------------------------------------------

export interface TrackingPersonRow {
    key: string;
    person: PlanTrackingPerson;
    label: string;
    isUnplanned: boolean;
    varianceTone: VarianceTone;
    /** The "Add to plan" fix of an unplanned person, when the attention list has one. */
    addFix: PlanTrackingAttentionItem | null;
}

export function personRows(
    people: PlanTrackingPerson[],
    attention: PlanTrackingAttentionItem[]
): TrackingPersonRow[] {
    return people.map((person, index) => {
        const isUnplanned = person.status === 'unplanned';
        const addFix = isUnplanned
            ? (attention.find(
                  (item) =>
                      item.fix.action === 'create_allocation' &&
                      item.member_id !== null &&
                      item.member_id === person.member_id
              ) ?? null)
            : null;
        const role = person.member_id && person.role_label ? person.role_label : null;
        return {
            key: person.allocation_id ?? person.member_id ?? `row-${index}`,
            person,
            label: role ? `${person.name} · ${role}` : person.name,
            isUnplanned,
            varianceTone: varianceTone(person.actual_to_date, person.planned_to_date),
            addFix,
        };
    });
}

// ---------------------------------------------------------------------------------------------
// Weekly chart (echarts option)
// ---------------------------------------------------------------------------------------------

export interface TrackingChartColors {
    planned: string;
    actual: string;
    baseline: string;
    label: string;
    splitLine: string;
    currentWeek: string;
}

export function trackingChartOption(
    weeks: PlanTrackingWeek[],
    currentWeek: string,
    hasBaseline: boolean,
    colors: TrackingChartColors
) {
    const labels = weeks.map((week) => shortWeekLabel(week.week_start));
    const currentIndex = weeks.findIndex((week) => week.week_start === currentWeek);
    const toHours = (seconds: number) => Math.round((seconds / 3600) * 10) / 10;
    const series: Record<string, unknown>[] = [
        {
            name: 'Planned',
            type: 'bar',
            data: weeks.map((week) => toHours(week.planned_seconds)),
            itemStyle: { color: colors.planned, borderRadius: [3, 3, 0, 0] },
            barGap: '10%',
            markArea:
                currentIndex >= 0
                    ? {
                          silent: true,
                          itemStyle: { color: colors.currentWeek },
                          label: { show: true, position: 'insideTop', color: colors.label },
                          data: [
                              [
                                  { xAxis: labels[currentIndex], name: 'This week' },
                                  { xAxis: labels[currentIndex] },
                              ],
                          ],
                      }
                    : undefined,
        },
        {
            name: 'Actual',
            type: 'bar',
            data: weeks.map((week) =>
                week.week_start > currentWeek ? null : toHours(week.actual_seconds)
            ),
            itemStyle: { color: colors.actual, borderRadius: [3, 3, 0, 0] },
        },
    ];
    if (hasBaseline) {
        series.push({
            name: 'Baseline',
            type: 'line',
            step: 'middle',
            symbol: 'none',
            data: weeks.map((week) => toHours(week.baseline_seconds ?? 0)),
            lineStyle: { color: colors.baseline, type: 'dashed', width: 1.5 },
            itemStyle: { color: colors.baseline },
        });
    }
    return {
        backgroundColor: 'transparent',
        tooltip: {
            trigger: 'axis',
            axisPointer: { type: 'shadow' },
            valueFormatter: (value: number | null) => (value === null ? '–' : `${value} h`),
        },
        legend: {
            top: 0,
            right: 0,
            itemWidth: 12,
            itemHeight: 8,
            textStyle: { color: colors.label, fontFamily: 'Inter, sans-serif', fontSize: 12 },
        },
        grid: { top: 32, right: 8, bottom: 24, left: 40 },
        xAxis: {
            type: 'category',
            data: labels,
            axisLine: { show: false },
            axisTick: { show: false },
            axisLabel: { color: colors.label, fontFamily: 'Inter, sans-serif', fontSize: 11 },
        },
        yAxis: {
            type: 'value',
            axisLabel: {
                color: colors.label,
                fontFamily: 'Inter, sans-serif',
                fontSize: 11,
                formatter: '{value} h',
            },
            splitLine: { lineStyle: { color: colors.splitLine } },
        },
        series,
    };
}
