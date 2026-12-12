import type { MyResourcing, MyResourcingLine, MyResourcingWeek } from '@/packages/api/src';
import type { ProjectShortcutItem } from '@/packages/ui/src/Project/projectShortcuts';

/**
 * Short hours label for plan figures: "12h", "1.5h", "45m", "0h".
 * Whole hours stay whole, other values get one decimal; under an hour shows minutes.
 */
export function formatPlanHours(seconds: number): string {
    if (seconds <= 0) {
        return '0h';
    }
    if (seconds < 3600) {
        return `${Math.max(1, Math.round(seconds / 60))}m`;
    }
    const hours = Math.round((seconds / 3600) * 10) / 10;
    return `${Number.isInteger(hours) ? hours : hours.toFixed(1)}h`;
}

/** "12h of 16h · 4h left" */
export function formatLineProgress(
    line: Pick<MyResourcingLine, 'planned_seconds' | 'logged_seconds' | 'left_seconds'>
): string {
    return `${formatPlanHours(line.logged_seconds)} of ${formatPlanHours(line.planned_seconds)} · ${formatPlanHours(line.left_seconds)} left`;
}

/** Logged share of the planned time, 0 to 100. */
export function progressPercent(loggedSeconds: number, plannedSeconds: number): number {
    if (plannedSeconds <= 0) {
        return loggedSeconds > 0 ? 100 : 0;
    }
    return Math.min(100, Math.round((loggedSeconds / plannedSeconds) * 100));
}

/** Most time left first, then most planned, then by project name. */
export function sortPlanLines<
    T extends Pick<MyResourcingLine, 'left_seconds' | 'planned_seconds' | 'project_name'>,
>(lines: T[]): T[] {
    return [...lines].sort(
        (a, b) =>
            b.left_seconds - a.left_seconds ||
            b.planned_seconds - a.planned_seconds ||
            a.project_name.localeCompare(b.project_name)
    );
}

/** The card is only worth showing with lines this week or planned hours in the coming weeks. */
export function hasPlanContent(plan: MyResourcing | null | undefined): boolean {
    if (!plan) {
        return false;
    }
    return plan.lines.length > 0 || plan.coming_up.some((week) => week.planned_seconds > 0);
}

/** Projects for the "Scheduled on this week" group of the project picker, with the hours left. */
export function plannedProjectHints(plan: MyResourcing | null | undefined): ProjectShortcutItem[] {
    if (!plan) {
        return [];
    }
    return sortPlanLines(plan.lines).map((line) => ({
        projectId: line.project_id,
        hint: `${formatPlanHours(line.left_seconds)} left`,
    }));
}

export type ComingUpBar = {
    weekStart: string;
    plannedSeconds: number;
    capacitySeconds: number;
    /** Height of the planned bar, 0 to 100, relative to the largest value of all weeks */
    plannedPercent: number;
    /** Position of the capacity mark, 0 to 100, on the same scale */
    capacityPercent: number;
    overCapacity: boolean;
};

/** Bars of the "Coming up" mini chart: planned time against capacity, on one scale for all weeks. */
export function comingUpBars(weeks: MyResourcingWeek[]): ComingUpBar[] {
    const max = Math.max(
        0,
        ...weeks.map((week) => Math.max(week.planned_seconds, week.capacity_seconds))
    );
    return weeks.map((week) => ({
        weekStart: week.week_start,
        plannedSeconds: week.planned_seconds,
        capacitySeconds: week.capacity_seconds,
        plannedPercent: max > 0 ? Math.round((week.planned_seconds / max) * 100) : 0,
        capacityPercent: max > 0 ? Math.round((week.capacity_seconds / max) * 100) : 0,
        overCapacity: week.planned_seconds > week.capacity_seconds,
    }));
}
