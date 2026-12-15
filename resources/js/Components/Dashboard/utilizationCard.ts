import type { UtilizationMonth, UtilizationPerson, UtilizationReport } from '@/packages/api/src';

/** Same threshold as the under_target flag of the report (UtilizationService::UNDER_TARGET_POINTS). */
export const UNDER_TARGET_POINTS = 10;

/** URL of the utilization report page. */
export const UTILIZATION_REPORT_URL = '/reporting/utilization';

/** "2026-12" for "2026-12-16". */
export function monthOf(day: string): string {
    return day.slice(0, 7);
}

function isWeekday(date: Date): boolean {
    const weekday = date.getUTCDay();
    return weekday !== 0 && weekday !== 6;
}

/**
 * Share of the month's weekdays (monday to friday) that have started by the end of `today` (Y-m-d), 0 to 1.
 * Used to compare utilization to date with the part of the target that should be reached by now.
 */
export function monthElapsedShare(today: string): number {
    const [year, month, day] = today.split('-').map(Number) as [number, number, number];
    const daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();
    let total = 0;
    let elapsed = 0;
    for (let d = 1; d <= daysInMonth; d++) {
        if (isWeekday(new Date(Date.UTC(year, month - 1, d)))) {
            total++;
            if (d <= day) {
                elapsed++;
            }
        }
    }
    return total > 0 ? elapsed / total : 1;
}

/** Part of the target to be reached by now, in percent, or null without target. */
export function expectedToDate(target: number | null, share: number): number | null {
    return target === null ? null : Math.round(target * share);
}

/**
 * More than UNDER_TARGET_POINTS under the part of the target that should be reached by now.
 * False without target or utilization.
 */
export function isBehindPace(
    utilization: number | null,
    target: number | null,
    share: number
): boolean {
    const expected = expectedToDate(target, share);
    return (
        utilization !== null && expected !== null && utilization < expected - UNDER_TARGET_POINTS
    );
}

export type UtilizationTone = 'good' | 'close' | 'behind' | 'none';

/** Colour of the utilization to date against the expected part of the target. */
export function utilizationTone(
    utilization: number | null,
    target: number | null,
    share: number
): UtilizationTone {
    const expected = expectedToDate(target, share);
    if (utilization === null || expected === null) {
        return 'none';
    }
    if (utilization >= expected) {
        return 'good';
    }
    return utilization >= expected - UNDER_TARGET_POINTS ? 'close' : 'behind';
}

export type UtilizationCardSummary = {
    /** Billable ÷ capacity of the full month, to date, in percent */
    utilization: number | null;
    /** Target in percent (blended for the team) */
    target: number | null;
    /** Part of the target that should be reached by now */
    expected: number | null;
    billableSeconds: number;
    capacitySeconds: number;
    targetSeconds: number | null;
    /** Firm planned billable ÷ capacity in percent */
    plannedUtilization: number | null;
    tone: UtilizationTone;
};

/** Figures of the "My utilization" card. No money. */
export function personSummary(
    person: UtilizationPerson | undefined,
    month: string,
    share: number
): UtilizationCardSummary | null {
    const figures = person?.months?.[month];
    if (!person || !figures) {
        return null;
    }
    return {
        utilization: figures.utilization,
        target: person.target,
        expected: expectedToDate(person.target, share),
        billableSeconds: figures.actual_billable_seconds,
        capacitySeconds: figures.capacity_seconds,
        targetSeconds: figures.target_seconds,
        plannedUtilization: figures.planned_utilization,
        tone: utilizationTone(figures.utilization, person.target, share),
    };
}

/**
 * Blended target of the people with a target: Σ target seconds ÷ Σ capacity, in percent.
 * Null if nobody with a target has capacity.
 */
export function blendedTarget(people: UtilizationPerson[], month: string): number | null {
    let targetSeconds = 0;
    let capacity = 0;
    for (const person of people) {
        const figures: UtilizationMonth | undefined = person.months?.[month];
        if (figures && figures.target_seconds !== null) {
            targetSeconds += figures.target_seconds;
            capacity += figures.capacity_seconds;
        }
    }
    return capacity > 0 ? Math.round((targetSeconds / capacity) * 100) : null;
}

/** People behind the pace of their target this month, most behind first. */
export function peopleBehindPace(
    people: UtilizationPerson[],
    month: string,
    share: number
): UtilizationPerson[] {
    const gap = (person: UtilizationPerson) =>
        (person.months?.[month]?.utilization ?? 0) - (expectedToDate(person.target, share) ?? 0);
    return people
        .filter((person) =>
            isBehindPace(person.months?.[month]?.utilization ?? null, person.target, share)
        )
        .sort((a, b) => gap(a) - gap(b) || a.name.localeCompare(b.name));
}

export type TeamUtilizationSummary = UtilizationCardSummary & {
    behindPace: UtilizationPerson[];
    peopleCount: number;
};

/** Figures of the "Team utilization" card: totals of the report and the blended target. */
export function teamSummary(
    report: UtilizationReport | undefined,
    month: string,
    share: number
): TeamUtilizationSummary | null {
    const totals = report?.totals[month];
    if (!report || !totals) {
        return null;
    }
    const target = blendedTarget(report.people, month);
    return {
        utilization: totals.utilization,
        target,
        expected: expectedToDate(target, share),
        billableSeconds: totals.actual_billable_seconds,
        capacitySeconds: totals.capacity_seconds,
        targetSeconds: totals.target_seconds,
        plannedUtilization: totals.planned_utilization,
        tone: utilizationTone(totals.utilization, target, share),
        behindPace: peopleBehindPace(report.people, month, share),
        peopleCount: report.people.length,
    };
}

/** Width of a value on the card's bar, 0 to 100: the bar goes to the larger of 100% and the values shown. */
export function barPercent(value: number | null, ...others: (number | null)[]): number {
    if (value === null) {
        return 0;
    }
    const max = Math.max(100, value, ...others.map((other) => other ?? 0));
    return Math.max(0, Math.min(100, Math.round((value / max) * 100)));
}

/** A8: the tone in words, so the colour is not the only signal. Null without target. */
export function toneLabel(tone: UtilizationTone): string | null {
    switch (tone) {
        case 'good':
            return 'On track';
        case 'close':
            return 'Slightly behind';
        case 'behind':
            return 'Behind';
        default:
            return null;
    }
}
