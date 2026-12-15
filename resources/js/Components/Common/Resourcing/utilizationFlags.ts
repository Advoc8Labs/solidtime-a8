import type { UtilizationReport } from '@/packages/api/src';

export type UtilizationFlagTone = 'red' | 'amber' | 'neutral';

type FlagInfo = { label: string; description: string; tone: UtilizationFlagTone };

/** Flags of the utilization report (U-D10), most important first. */
export const UTILIZATION_FLAGS: Record<string, FlagInfo> = {
    cap_over: { label: 'over cap', description: 'Contract cap exceeded', tone: 'red' },
    over_capacity: {
        label: 'over capacity',
        description: 'Tracked more than their capacity',
        tone: 'red',
    },
    under_target: {
        label: 'under target',
        description: 'Completed month, more than 10 points under target.',
        tone: 'amber',
    },
    cap_near: { label: 'near cap', description: '90% of the contract cap used', tone: 'amber' },
    bench: {
        label: 'bench',
        description: 'Firm billable plan more than 10 points under target',
        tone: 'amber',
    },
    off_plan: {
        label: 'off plan',
        description: 'More than 20% of tracked time on unplanned work',
        tone: 'neutral',
    },
};

const FLAG_ORDER = Object.keys(UTILIZATION_FLAGS);

function flagRank(flag: string): number {
    const index = FLAG_ORDER.indexOf(flag);
    return index === -1 ? FLAG_ORDER.length : index;
}

/** The flags sorted by importance; unknown flags last, in their order. */
export function sortFlags(flags: string[]): string[] {
    return [...flags].sort((a, b) => flagRank(a) - flagRank(b));
}

/** Active flags per member in the month, only members with at least one flag. */
export function flagsByMember(
    report: UtilizationReport | undefined,
    month: string
): Record<string, string[]> {
    const result: Record<string, string[]> = {};
    for (const person of report?.people ?? []) {
        const flags = person.months?.[month]?.flags ?? [];
        if (flags.length > 0) {
            result[person.member_id] = sortFlags(flags);
        }
    }
    return result;
}

export type FlagChip = { label: string; title: string; tone: UtilizationFlagTone };

/** A8: the description of a flag; "under target" uses the organization's amber band like the API. */
export function flagChipDescription(flag: string, amberPoints?: number): string {
    if (flag === 'under_target' && amberPoints !== undefined) {
        return `Completed month, more than ${amberPoints} points under target.`;
    }
    return UTILIZATION_FLAGS[flag]?.description ?? flag;
}

/** One small chip for a person: the most important flag, "+n" for the others, all of them in the title. */
export function flagChip(flags: string[] | undefined, amberPoints?: number): FlagChip | null {
    if (!flags || flags.length === 0) {
        return null;
    }
    const sorted = sortFlags(flags);
    const first = sorted[0]!;
    const info = UTILIZATION_FLAGS[first];
    const label =
        (info?.label ?? first.replace(/_/g, ' ')) +
        (sorted.length > 1 ? ` +${sorted.length - 1}` : '');
    const title =
        'Utilization this month: ' +
        sorted.map((flag) => flagChipDescription(flag, amberPoints)).join(' · ');
    return { label, title, tone: info?.tone ?? 'neutral' };
}

/** Tailwind classes of a chip tone. */
export function flagChipClasses(tone: UtilizationFlagTone): string {
    switch (tone) {
        case 'red':
            return 'bg-red-500/15 text-red-700 dark:text-red-300';
        case 'amber':
            return 'bg-amber-500/15 text-amber-700 dark:text-amber-300';
        default:
            return 'bg-secondary text-text-secondary';
    }
}
