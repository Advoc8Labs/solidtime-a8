// A8: plan vs actual (Reporting → Plan vs actual, and the variance on the project Tracking tab).

import type {
    PlanVsActualClient,
    PlanVsActualFigures,
    PlanVsActualProject,
    PlanVsActualQuery,
    PlanVsActualStatus,
} from '@/packages/api/src';

const MINUS = '−';

export const VARIANCE_STATUS_LABEL: Record<PlanVsActualStatus, string> = {
    over: 'Over plan',
    under: 'Under plan',
    on_track: 'On plan',
    unplanned: 'No plan',
    no_activity: 'No activity',
};

/** Badge colours: flagged statuses red or amber, on plan green, nothing to compare grey. */
export const VARIANCE_STATUS_CLASS: Record<PlanVsActualStatus, string> = {
    over: 'bg-red-500/15 text-red-600 dark:text-red-400',
    under: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
    on_track: 'bg-green-500/15 text-green-700 dark:text-green-400',
    unplanned: 'bg-red-500/15 text-red-600 dark:text-red-400',
    no_activity: 'bg-secondary text-text-tertiary',
};

/** "+12.5%", "−8%", "0%", or "–" when nothing was planned. */
export function formatVariancePercent(percent: number | null | undefined): string {
    if (percent === null || percent === undefined) return '–';
    const rounded = Math.round(percent * 10) / 10;
    const text = Math.abs(rounded).toLocaleString('en-US', { maximumFractionDigits: 1 });
    if (rounded > 0) return `+${text}%`;
    if (rounded < 0) return `${MINUS}${text}%`;
    return '0%';
}

/** Hours with one decimal and a sign for variances: "+12.5 h", "−3 h". */
export function formatHours(seconds: number, signed = false): string {
    const hours = Math.round((Math.abs(seconds) / 3600) * 10) / 10;
    const text = hours.toLocaleString('en-US', { maximumFractionDigits: 1 });
    if (!signed || hours === 0) {
        return `${seconds < 0 && hours !== 0 ? MINUS : ''}${text} h`;
    }
    return `${seconds > 0 ? '+' : MINUS}${text} h`;
}

/** "Outside ±10%" style explanation of the flag. */
export function thresholdText(threshold: number): string {
    return `flagged outside ±${threshold}% of the plan`;
}

export type PlanVsActualFilters = {
    compare: 'latest' | 'baseline' | 'live';
    /** First and last week of the window (any date in it, YYYY-MM-DD); null: whole plan up to this week */
    from: string | null;
    to: string | null;
    clientIds: string[];
    includeArchived: boolean;
    includeWithoutPlan: boolean;
};

export function buildPlanVsActualQuery(filters: PlanVsActualFilters): PlanVsActualQuery {
    const query: PlanVsActualQuery = {
        compare: filters.compare,
        include_archived: filters.includeArchived ? 'true' : 'false',
        include_without_plan: filters.includeWithoutPlan ? 'true' : 'false',
    };
    if (filters.from) query.from = filters.from;
    if (filters.to) query.to = filters.to;
    if (filters.clientIds.length > 0) query.client_ids = filters.clientIds;
    return query;
}

export type ClientGroup = {
    client: PlanVsActualClient;
    projects: PlanVsActualProject[];
};

/** Projects under their client row, in the order of the client roll-up. */
export function groupByClient(
    clients: PlanVsActualClient[],
    projects: PlanVsActualProject[]
): ClientGroup[] {
    return clients.map((client) => ({
        client,
        projects: projects.filter((project) => project.client_id === client.client_id),
    }));
}

/** Share of the plan that is used: actual ÷ planned in percent, null without a plan. */
export function burnPercent(figures: PlanVsActualFigures): number | null {
    if (figures.planned_seconds <= 0) return null;
    return Math.round((figures.actual_seconds * 100) / figures.planned_seconds);
}

/** Only the flagged projects, when the "Flagged only" filter is on. */
export function filterFlagged<T extends { flagged: boolean }>(
    rows: T[],
    flaggedOnly: boolean
): T[] {
    return flaggedOnly ? rows.filter((row) => row.flagged) : rows;
}
