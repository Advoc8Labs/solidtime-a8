/**
 * Pure logic behind plan versions on the Plan tab (R7): the status chip, the approve / unsaved changes banner,
 * the "Dates moved" dialog and the diff rows of the change dialog and history panel. No Vue or API imports here,
 * so it stays unit-testable.
 */
import type {
    ClientSignoff,
    PlanDiffLine,
    PlanLine,
    PlanProject,
    PlanStatus,
    PlanVersion,
    PlanVersionSummary,
    ProjectPlan,
    UpdateProjectPlanBody,
} from '@/packages/api/src';
import { addDays, formatHours, mondayOf } from './planGrid';

const DAY_MS = 24 * 60 * 60 * 1000;
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const MINUS = '−';

// ---------------------------------------------------------------------------------------------
// Formatting
// ---------------------------------------------------------------------------------------------

/** "12 h", "7.5 h", "0 h". */
export function formatHoursLabel(seconds: number): string {
    return `${formatHours(Math.abs(seconds)) || '0'} h`;
}

/** "+16 h", "−4 h", "0 h". */
export function formatSignedHours(seconds: number): string {
    if (!seconds) return '0 h';
    return `${seconds > 0 ? '+' : MINUS}${formatHoursLabel(seconds)}`;
}

/** "+$1,200", "−$40", "$0" from a formatted amount without a sign. */
export function formatSignedMoney(cents: number, format: (cents: number) => string): string {
    if (!cents) return format(0);
    return `${cents > 0 ? '+' : MINUS}${format(Math.abs(cents))}`;
}

/** "Dec 7" for a `YYYY-MM-DD` date. */
export function shortDate(date: string): string {
    const [, month, day] = date.slice(0, 10).split('-').map(Number);
    return `${MONTHS[(month ?? 1) - 1]} ${day ?? 1}`;
}

// ---------------------------------------------------------------------------------------------
// Status chip
// ---------------------------------------------------------------------------------------------

/** Draft (no plan status), Estimate, or "Approved · v2" with the latest version number. */
export function planStatusLabel(
    status: PlanStatus,
    latestVersion: Pick<PlanVersionSummary, 'number'> | null | undefined
): string {
    switch (status) {
        case 'estimate':
            return 'Estimate';
        case 'approved':
            return latestVersion ? `Approved · v${latestVersion.number}` : 'Approved';
        default:
            return 'Draft';
    }
}

// ---------------------------------------------------------------------------------------------
// Banner
// ---------------------------------------------------------------------------------------------

export type PlanBannerState =
    | { kind: 'none' }
    | { kind: 'approve'; status: PlanStatus }
    | {
          kind: 'changes';
          count: number;
          versionNumber: number;
          /** Live planned seconds minus the latest version's. */
          secondsDelta: number;
          /** Live planned bill amount minus the latest version's; null when either side has none. */
          billableDelta: number | null;
          canSave: boolean;
          canDiscard: boolean;
      };

export interface PlanBannerPermissions {
    canApprove: boolean;
    canPlan: boolean;
}

/**
 * What the banner above the toolbar shows:
 * - before the first version: "Approve plan" for people who may approve, once the plan has lines;
 * - after: the unsaved change count with "Save as change" (approve permission) and "Discard" (plan permission),
 *   hidden when nothing changed since the latest version.
 */
export function planBannerState(
    plan: Pick<
        ProjectPlan,
        'project' | 'lines' | 'latest_version' | 'unsaved_change_count' | 'totals'
    >,
    permissions: PlanBannerPermissions
): PlanBannerState {
    const latest = plan.latest_version;
    if (!latest) {
        if (
            permissions.canApprove &&
            plan.project.plan_status !== 'approved' &&
            plan.lines.length > 0
        ) {
            return { kind: 'approve', status: plan.project.plan_status };
        }
        return { kind: 'none' };
    }
    const count = plan.unsaved_change_count ?? 0;
    if (count <= 0 || !(permissions.canApprove || permissions.canPlan)) {
        return { kind: 'none' };
    }
    const liveBillable = plan.totals.planned_billable;
    const versionBillable = latest.total_billable;
    return {
        kind: 'changes',
        count,
        versionNumber: latest.number,
        secondsDelta: plan.totals.planned_seconds - latest.total_seconds,
        billableDelta:
            typeof liveBillable === 'number' && typeof versionBillable === 'number'
                ? liveBillable - versionBillable
                : null,
        canSave: permissions.canApprove,
        canDiscard: permissions.canPlan,
    };
}

// ---------------------------------------------------------------------------------------------
// Versions and sign-off
// ---------------------------------------------------------------------------------------------

export const SIGNOFF_OPTIONS: { value: ClientSignoff; label: string; hint: string }[] = [
    {
        value: 'not_needed',
        label: 'Not needed',
        hint: 'Internal change, nothing for the client to approve.',
    },
    { value: 'pending', label: 'Pending', hint: 'Waiting for the client to approve it.' },
    {
        value: 'approved',
        label: 'Approved',
        hint: 'The client approved it (email, PO, signed change).',
    },
];

export function signoffLabel(signoff: ClientSignoff): string {
    return SIGNOFF_OPTIONS.find((option) => option.value === signoff)?.label ?? signoff;
}

/** "Baseline · v0" or "Change 2 · v2". */
export function versionTitle(version: Pick<PlanVersion, 'number' | 'kind'>): string {
    return version.kind === 'baseline' || version.number === 0
        ? `Baseline · v${version.number}`
        : `Change ${version.number} · v${version.number}`;
}

// ---------------------------------------------------------------------------------------------
// Diff rows
// ---------------------------------------------------------------------------------------------

export interface PlanDiffRow {
    id: string;
    change: PlanDiffLine['change'];
    /** The line's name; "Designer → Sam Okafor" when a role line got a person. */
    name: string;
    /** "Added", "Removed", or what changed: "Hours, note". */
    changeLabel: string;
    /** "40 h → 56 h". */
    hours: string;
    /** "+16 h". */
    delta: string;
    deltaSign: -1 | 0 | 1;
    /** Up to `maxWeeks` week deltas: "Dec 7 +8 h, Dec 14 −4 h, +2 more weeks". Empty without week changes. */
    weeks: string;
}

const FIELD_LABELS: Record<PlanDiffLine['changed_fields'][number], string> = {
    weeks: 'hours',
    member_id: 'person',
    role_label: 'role',
    is_tentative: 'tentative',
    note: 'note',
};

function lineFieldsName(fields: PlanDiffLine['before']): string | null {
    if (!fields) return null;
    return fields.member_name ?? fields.role_label ?? null;
}

function capitalize(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

export function diffRowName(line: PlanDiffLine): string {
    const before = lineFieldsName(line.before);
    const after = lineFieldsName(line.after);
    if (line.change === 'changed' && before && after && before !== after) {
        return `${before} → ${after}`;
    }
    return after ?? before ?? line.member_name ?? line.role_label ?? 'Line';
}

export function diffRowChangeLabel(line: PlanDiffLine): string {
    if (line.change === 'added') return 'Added';
    if (line.change === 'removed') return 'Removed';
    const labels = line.changed_fields.map((field) => {
        if (field === 'is_tentative' && line.after) {
            return line.after.is_tentative ? 'marked tentative' : 'marked firm';
        }
        if (field === 'weeks' && line.seconds_delta === 0) {
            return 'hours moved';
        }
        return FIELD_LABELS[field] ?? field;
    });
    return labels.length > 0 ? capitalize(labels.join(', ')) : 'Changed';
}

export function diffWeeksSummary(weeks: Record<string, number>, maxWeeks = 3): string {
    const entries = Object.entries(weeks)
        .filter(([, seconds]) => seconds !== 0)
        .sort(([a], [b]) => a.localeCompare(b));
    if (entries.length === 0) return '';
    const shown = entries
        .slice(0, maxWeeks)
        .map(([week, seconds]) => `${shortDate(week)} ${formatSignedHours(seconds)}`);
    const rest = entries.length - maxWeeks;
    if (rest > 0) shown.push(`+${rest} more week${rest === 1 ? '' : 's'}`);
    return shown.join(', ');
}

export function formatDiffRow(line: PlanDiffLine, maxWeeks = 3): PlanDiffRow {
    return {
        id: line.id,
        change: line.change,
        name: diffRowName(line),
        changeLabel: diffRowChangeLabel(line),
        hours: `${formatHoursLabel(line.seconds_before)} → ${formatHoursLabel(line.seconds_after)}`,
        delta: formatSignedHours(line.seconds_delta),
        deltaSign: line.seconds_delta > 0 ? 1 : line.seconds_delta < 0 ? -1 : 0,
        weeks: diffWeeksSummary(line.weeks, maxWeeks),
    };
}

/** Added lines first, then changed, then removed; by name within each group. */
export function sortDiffRows(rows: PlanDiffRow[]): PlanDiffRow[] {
    const order: Record<PlanDiffRow['change'], number> = { added: 0, changed: 1, removed: 2 };
    return [...rows].sort(
        (a, b) => order[a.change] - order[b.change] || a.name.localeCompare(b.name)
    );
}

// ---------------------------------------------------------------------------------------------
// Dates moved
// ---------------------------------------------------------------------------------------------

export type PlanShiftChoice = 'shift' | 'keep' | 'fit';

export interface PlanWindowChange {
    from: { starts_on: string | null; ends_on: string | null };
    to: { starts_on: string | null; ends_on: string | null };
    startChanged: boolean;
    endChanged: boolean;
    /** Whole weeks the start's week moved (later > 0); null when the old or the new start is empty. */
    weeks: number | null;
    canShift: boolean;
    canFit: boolean;
    defaultChoice: PlanShiftChoice;
}

function toUtcMs(date: string): number {
    const [year, month, day] = date.slice(0, 10).split('-').map(Number);
    return Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1);
}

/** Weeks between the weeks of two dates (ISO weeks, by their mondays). */
export function weekDelta(from: string, to: string): number {
    return Math.round((toUtcMs(mondayOf(to)) - toUtcMs(mondayOf(from))) / (7 * DAY_MS));
}

export function planWindowChange(
    project: Pick<PlanProject, 'starts_on' | 'ends_on'>,
    body: UpdateProjectPlanBody
): PlanWindowChange {
    const to = {
        starts_on: body.starts_on === undefined ? project.starts_on : body.starts_on,
        ends_on: body.ends_on === undefined ? project.ends_on : body.ends_on,
    };
    const startChanged = to.starts_on !== project.starts_on;
    const endChanged = to.ends_on !== project.ends_on;
    const weeks =
        project.starts_on && to.starts_on ? weekDelta(project.starts_on, to.starts_on) : null;
    const canShift = weeks !== null && weeks !== 0;
    const canFit = !!to.starts_on && !!to.ends_on;
    return {
        from: { starts_on: project.starts_on, ends_on: project.ends_on },
        to,
        startChanged,
        endChanged,
        weeks,
        canShift,
        canFit,
        defaultChoice: startChanged && canShift ? 'shift' : 'keep',
    };
}

/** The dialog only asks when the dates change on a plan that has lines. */
export function needsShiftDialog(
    plan: Pick<ProjectPlan, 'project' | 'lines'>,
    body: UpdateProjectPlanBody
): boolean {
    if (plan.lines.length === 0) return false;
    const change = planWindowChange(plan.project, body);
    return change.startChanged || change.endChanged;
}

/** "2 weeks later", "1 week earlier", "same week". */
export function weekDeltaLabel(weeks: number): string {
    if (weeks === 0) return 'same week';
    const n = Math.abs(weeks);
    return `${n} week${n === 1 ? '' : 's'} ${weeks > 0 ? 'later' : 'earlier'}`;
}

/** The project window after "Shift everyone": both dates move by whole weeks (R4). */
export function windowAfterShift(
    project: Pick<PlanProject, 'starts_on' | 'ends_on'>,
    weeks: number
): { starts_on: string | null; ends_on: string | null } {
    return {
        starts_on: project.starts_on ? addDays(project.starts_on, weeks * 7) : null,
        ends_on: project.ends_on ? addDays(project.ends_on, weeks * 7) : null,
    };
}

/**
 * After "Shift everyone" the server has moved the window by whole weeks. The dates the user typed (or the estimate
 * flag) still need saving when they differ from that.
 */
export function needsWindowSaveAfterShift(
    project: Pick<PlanProject, 'starts_on' | 'ends_on' | 'plan_status'>,
    body: UpdateProjectPlanBody,
    weeks: number
): boolean {
    const shifted = windowAfterShift(project, weeks);
    const change = planWindowChange(project, body);
    return (
        shifted.starts_on !== change.to.starts_on ||
        shifted.ends_on !== change.to.ends_on ||
        (body.plan_status !== undefined && body.plan_status !== project.plan_status)
    );
}

/** Lines "Fit to new dates" stretches: every line with hours. */
export function linesToFit(lines: PlanLine[]): PlanLine[] {
    return lines.filter((line) => line.total_seconds > 0);
}
