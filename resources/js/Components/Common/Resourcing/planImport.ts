import type {
    PlanImportCommitRow,
    PlanImportPreviewRow,
    PlanLine,
    Project,
} from '@/packages/api/src';
import { addDays, mondayOf, weeksBetween } from './planGrid';

/** Largest file or pasted text the preview endpoint accepts. */
export const MAX_IMPORT_BYTES = 5 * 1024 * 1024;

/** What a sheet row turns into: a person's line, a role-only line, or nothing. */
export type ImportRowMapping =
    { kind: 'member'; memberId: string } | { kind: 'role'; roleLabel: string } | { kind: 'skip' };

/** Whether the row needs a look before importing (no person found, or more than one). */
export function needsAttention(row: PlanImportPreviewRow): boolean {
    return row.match.status !== 'matched';
}

/**
 * The mapping a row starts with: the matched person, else a role-only line named after the row. Ambiguous rows
 * also start as role lines, so nothing is booked on a guessed person.
 */
export function initialMapping(row: PlanImportPreviewRow): ImportRowMapping {
    if (row.match.status === 'matched' && row.match.member_id) {
        return { kind: 'member', memberId: row.match.member_id };
    }
    return { kind: 'role', roleLabel: row.role_label || row.name };
}

/** Value of a mapping in the row's `<select>`: `member:<id>`, `role` or `skip`. */
export function mappingToValue(mapping: ImportRowMapping): string {
    switch (mapping.kind) {
        case 'member':
            return `member:${mapping.memberId}`;
        case 'role':
            return 'role';
        default:
            return 'skip';
    }
}

/** Mapping for a `<select>` value; a role line keeps the row's label. */
export function valueToMapping(value: string, row: PlanImportPreviewRow): ImportRowMapping {
    if (value.startsWith('member:') && value.length > 'member:'.length) {
        return { kind: 'member', memberId: value.slice('member:'.length) };
    }
    if (value === 'skip') {
        return { kind: 'skip' };
    }
    return { kind: 'role', roleLabel: row.role_label || row.name };
}

/**
 * Member options of a row's select: the row's candidates (ambiguous) or its matched person first, then everyone
 * else by name.
 */
export function memberOptionsFor<T extends { id: string; name: string }>(
    row: PlanImportPreviewRow,
    members: T[]
): T[] {
    const preferred = new Set<string>(row.match.candidates.map((candidate) => candidate.member_id));
    if (row.match.member_id) preferred.add(row.match.member_id);
    return [...members].sort((a, b) => {
        const aPreferred = preferred.has(a.id) ? 0 : 1;
        const bPreferred = preferred.has(b.id) ? 0 : 1;
        return aPreferred - bPreferred || a.name.localeCompare(b.name);
    });
}

/** Rows for the commit request; skipped rows and rows without hours are left out. */
export function commitRows(
    rows: PlanImportPreviewRow[],
    mappings: ImportRowMapping[]
): PlanImportCommitRow[] {
    const result: PlanImportCommitRow[] = [];
    rows.forEach((row, index) => {
        const mapping = mappings[index] ?? initialMapping(row);
        if (mapping.kind === 'skip' || Object.keys(row.weeks).length === 0) return;
        if (mapping.kind === 'member') {
            result.push({ name: row.name, member_id: mapping.memberId, weeks: { ...row.weeks } });
        } else {
            const roleLabel = mapping.roleLabel.trim() || row.name;
            result.push({ name: row.name, role_label: roleLabel, weeks: { ...row.weeks } });
        }
    });
    return result;
}

/** Members that get more than one row (their hours are added up into one line). */
export function membersWithSeveralRows(mappings: ImportRowMapping[]): Set<string> {
    const seen = new Set<string>();
    const repeated = new Set<string>();
    for (const mapping of mappings) {
        if (mapping.kind !== 'member') continue;
        if (seen.has(mapping.memberId)) repeated.add(mapping.memberId);
        seen.add(mapping.memberId);
    }
    return repeated;
}

/** Total seconds of the rows that will be imported. */
export function importTotalSeconds(
    rows: PlanImportPreviewRow[],
    mappings: ImportRowMapping[]
): number {
    return rows.reduce((sum, row, index) => {
        const mapping = mappings[index] ?? initialMapping(row);
        return mapping.kind === 'skip' ? sum : sum + row.total_seconds;
    }, 0);
}

/** Mondays that have hours in any row, sorted. */
export function weeksWithHours(rows: PlanImportPreviewRow[]): string[] {
    const weeks = new Set<string>();
    for (const row of rows) {
        for (const [week, seconds] of Object.entries(row.weeks)) {
            if (seconds > 0) weeks.add(week);
        }
    }
    return [...weeks].sort();
}

/** First monday, last sunday and the number of weeks of a list of mondays; null if empty. */
export function weekRange(weeks: string[]): { from: string; to: string; count: number } | null {
    if (weeks.length === 0) return null;
    const sorted = [...weeks].sort();
    const from = mondayOf(sorted[0]!);
    const lastMonday = mondayOf(sorted[sorted.length - 1]!);
    return { from, to: addDays(lastMonday, 6), count: weeksBetween(from, lastMonday).length };
}

/** Whether a file is read as a spreadsheet (XLSX) rather than as CSV text. */
export function isSpreadsheetFile(name: string): boolean {
    return name.toLowerCase().endsWith('.xlsx');
}

/** Whether the file can be imported, by its name. */
export function isImportableFile(name: string): boolean {
    return /\.(csv|tsv|txt|xlsx)$/i.test(name);
}

/** Scale typed as a percentage: empty is "no scaling" (null), otherwise a whole number from 1 to 1000. */
export function parseScalePercent(input: string): number | null | 'invalid' {
    const text = input.trim().replace(/%$/, '').trim();
    if (text === '') return null;
    if (!/^\d+$/.test(text)) return 'invalid';
    const value = Number(text);
    return value >= 1 && value <= 1000 ? value : 'invalid';
}

/** The week a copy or W1 column starts on by default: the project start, else the current week. */
export function defaultFirstWeek(projectStartsOn: string | null, today: string): string {
    return mondayOf(projectStartsOn ?? today);
}

/** Summary of a source plan for the copy dialog. */
export function sourcePlanSummary(
    lines: Pick<PlanLine, 'member_id' | 'weeks'>[],
    includeRoles: boolean
): { lineCount: number; totalSeconds: number; firstWeek: string | null; weekCount: number } {
    const copied = includeRoles ? lines : lines.filter((line) => line.member_id !== null);
    let totalSeconds = 0;
    const weeks: string[] = [];
    for (const line of copied) {
        for (const week of line.weeks) {
            if (week.seconds <= 0) continue;
            totalSeconds += week.seconds;
            weeks.push(week.week_start);
        }
    }
    const range = weekRange(weeks);
    return {
        lineCount: copied.length,
        totalSeconds,
        firstWeek: range?.from ?? null,
        weekCount: range?.count ?? 0,
    };
}

/** Seconds after scaling by a percentage, rounded to whole minutes (the server does the same per week). */
export function scaledSeconds(seconds: number, percent: number | null): number {
    if (percent === null || percent === 100) return seconds;
    return Math.round((seconds * percent) / 100 / 60) * 60;
}

/** Projects that can be a copy source: not the target, active ones first, then by name. */
export function copySourceProjects<T extends Pick<Project, 'id' | 'name' | 'is_archived'>>(
    projects: T[],
    targetProjectId: string,
    search: string
): T[] {
    const term = search.trim().toLowerCase();
    return projects
        .filter((project) => project.id !== targetProjectId)
        .filter((project) => term === '' || project.name.toLowerCase().includes(term))
        .sort(
            (a, b) => Number(a.is_archived) - Number(b.is_archived) || a.name.localeCompare(b.name)
        );
}
