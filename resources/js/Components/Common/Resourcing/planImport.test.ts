import { describe, expect, it } from 'vitest';
import type { PlanImportPreviewRow } from '@/packages/api/src';
import {
    commitRows,
    copySourceProjects,
    defaultFirstWeek,
    employmentLabel,
    importTotalSeconds,
    initialMapping,
    isImportableFile,
    isSpreadsheetFile,
    mappingChecks,
    mappingToValue,
    memberOptionsFor,
    membersWithSeveralRows,
    monthlyBreakdown,
    needsAttention,
    parseScalePercent,
    scaledSeconds,
    sourcePlanSummary,
    valueToMapping,
    weekRange,
    weeksWithHours,
    type ImportRowMapping,
} from './planImport';

const HOUR = 3600;

function row(overrides: Partial<PlanImportPreviewRow> = {}): PlanImportPreviewRow {
    return {
        row: 2,
        name: 'Anna Berg',
        role: null,
        role_label: 'Anna Berg',
        match: {
            status: 'matched',
            member_id: 'm-anna',
            member_name: 'Anna Berg',
            matched_by: 'name',
            candidates: [],
        },
        weeks: { '2027-01-04': 8 * HOUR, '2027-01-11': 4 * HOUR },
        total_seconds: 12 * HOUR,
        ...overrides,
    };
}

const unmatched = row({
    name: 'Designer',
    role_label: 'Designer',
    match: {
        status: 'unmatched',
        member_id: null,
        member_name: null,
        matched_by: null,
        candidates: [],
    },
    weeks: { '2027-01-18': 10 * HOUR },
    total_seconds: 10 * HOUR,
});

const ambiguous = row({
    name: 'Editor',
    role_label: 'Editor',
    match: {
        status: 'ambiguous',
        member_id: null,
        member_name: null,
        matched_by: 'job_title',
        candidates: [
            { member_id: 'm-ben', member_name: 'Ben', job_title: 'Editor' },
            { member_id: 'm-cleo', member_name: 'Cleo', job_title: 'Editor' },
        ],
    },
});

describe('initialMapping', () => {
    it('maps a matched row to its person', () => {
        expect(initialMapping(row())).toEqual({ kind: 'member', memberId: 'm-anna' });
        expect(needsAttention(row())).toBe(false);
    });

    it('maps unmatched and ambiguous rows to a role line and flags them', () => {
        expect(initialMapping(unmatched)).toEqual({ kind: 'role', roleLabel: 'Designer' });
        expect(initialMapping(ambiguous)).toEqual({ kind: 'role', roleLabel: 'Editor' });
        expect(needsAttention(unmatched)).toBe(true);
        expect(needsAttention(ambiguous)).toBe(true);
    });
});

describe('mapping select values', () => {
    it('round-trips every kind of mapping', () => {
        const mappings: ImportRowMapping[] = [
            { kind: 'member', memberId: 'm-1' },
            { kind: 'role', roleLabel: 'Anna Berg' },
            { kind: 'skip' },
        ];
        for (const mapping of mappings) {
            expect(valueToMapping(mappingToValue(mapping), row())).toEqual(mapping);
        }
    });

    it('falls back to a role line for unknown values', () => {
        expect(valueToMapping('member:', unmatched)).toEqual({
            kind: 'role',
            roleLabel: 'Designer',
        });
    });
});

describe('memberOptionsFor', () => {
    it('lists the candidates first, then everyone by name', () => {
        const members = [
            { id: 'm-zoe', name: 'Zoe' },
            { id: 'm-cleo', name: 'Cleo' },
            { id: 'm-al', name: 'Al' },
            { id: 'm-ben', name: 'Ben' },
        ];
        expect(memberOptionsFor(ambiguous, members).map((m) => m.id)).toEqual([
            'm-ben',
            'm-cleo',
            'm-al',
            'm-zoe',
        ]);
    });
});

describe('commitRows', () => {
    it('builds person and role rows and leaves out skipped ones', () => {
        const rows = [row(), unmatched, ambiguous];
        const mappings: ImportRowMapping[] = [
            { kind: 'member', memberId: 'm-anna' },
            { kind: 'role', roleLabel: ' Designer ' },
            { kind: 'skip' },
        ];
        expect(commitRows(rows, mappings)).toEqual([
            {
                name: 'Anna Berg',
                member_id: 'm-anna',
                weeks: { '2027-01-04': 8 * HOUR, '2027-01-11': 4 * HOUR },
            },
            { name: 'Designer', role_label: 'Designer', weeks: { '2027-01-18': 10 * HOUR } },
        ]);
    });

    it('uses the initial mapping for rows without one', () => {
        expect(commitRows([unmatched], [])).toEqual([
            { name: 'Designer', role_label: 'Designer', weeks: { '2027-01-18': 10 * HOUR } },
        ]);
    });
});

describe('totals and weeks', () => {
    it('sums the imported rows only', () => {
        const rows = [row(), unmatched];
        expect(importTotalSeconds(rows, [])).toBe(22 * HOUR);
        expect(
            importTotalSeconds(rows, [{ kind: 'member', memberId: 'x' }, { kind: 'skip' }])
        ).toBe(12 * HOUR);
    });

    it('finds members with more than one row', () => {
        expect([
            ...membersWithSeveralRows([
                { kind: 'member', memberId: 'a' },
                { kind: 'member', memberId: 'b' },
                { kind: 'member', memberId: 'a' },
                { kind: 'role', roleLabel: 'x' },
            ]),
        ]).toEqual(['a']);
    });

    it('lists the weeks with hours and their range', () => {
        const weeks = weeksWithHours([row(), unmatched]);
        expect(weeks).toEqual(['2027-01-04', '2027-01-11', '2027-01-18']);
        expect(weekRange(weeks)).toEqual({ from: '2027-01-04', to: '2027-01-24', count: 3 });
        expect(weekRange([])).toBeNull();
    });
});

describe('files and inputs', () => {
    it('recognises importable files', () => {
        expect(isImportableFile('People Time - Hours Calculator.csv')).toBe(true);
        expect(isImportableFile('sheet.XLSX')).toBe(true);
        expect(isImportableFile('sheet.pdf')).toBe(false);
        expect(isSpreadsheetFile('sheet.xlsx')).toBe(true);
        expect(isSpreadsheetFile('sheet.csv')).toBe(false);
    });

    it('parses a scale percentage', () => {
        expect(parseScalePercent('')).toBeNull();
        expect(parseScalePercent('75')).toBe(75);
        expect(parseScalePercent(' 120 % ')).toBe(120);
        expect(parseScalePercent('0')).toBe('invalid');
        expect(parseScalePercent('1001')).toBe('invalid');
        expect(parseScalePercent('7.5')).toBe('invalid');
    });

    it('scales to whole minutes', () => {
        expect(scaledSeconds(10 * HOUR, 75)).toBe(27000);
        expect(scaledSeconds(100, null)).toBe(100);
        expect(scaledSeconds(100, 100)).toBe(100);
        expect(scaledSeconds(3600, 33)).toBe(1200);
    });

    it('defaults the first week to the project start, else this week', () => {
        expect(defaultFirstWeek('2027-02-03', '2026-12-16')).toBe('2027-02-01');
        expect(defaultFirstWeek(null, '2026-12-16')).toBe('2026-12-14');
    });
});

describe('copy source', () => {
    it('summarises the lines that will be copied', () => {
        const lines = [
            {
                member_id: 'm-anna',
                weeks: [
                    { week_start: '2026-03-02', seconds: 10 * HOUR },
                    { week_start: '2026-03-09', seconds: 10 * HOUR },
                ],
            },
            { member_id: null, weeks: [{ week_start: '2026-02-23', seconds: 4 * HOUR }] },
        ];
        expect(sourcePlanSummary(lines, true)).toEqual({
            lineCount: 2,
            totalSeconds: 24 * HOUR,
            firstWeek: '2026-02-23',
            weekCount: 3,
        });
        expect(sourcePlanSummary(lines, false)).toEqual({
            lineCount: 1,
            totalSeconds: 20 * HOUR,
            firstWeek: '2026-03-02',
            weekCount: 2,
        });
    });

    it('lists other projects, active ones first', () => {
        const projects = [
            { id: 'p1', name: 'Launch', is_archived: false },
            { id: 'p2', name: 'Archive film', is_archived: true },
            { id: 'p3', name: 'Brand film', is_archived: false },
        ];
        expect(copySourceProjects(projects, 'p1', '').map((p) => p.id)).toEqual(['p3', 'p2']);
        expect(copySourceProjects(projects, 'p1', 'FILM').map((p) => p.id)).toEqual(['p3', 'p2']);
        expect(copySourceProjects(projects, 'p1', 'brand').map((p) => p.id)).toEqual(['p3']);
    });
});

describe('employmentLabel', () => {
    it('tags staff, freelancers and crew', () => {
        expect(employmentLabel('fte')).toBe('Staff');
        expect(employmentLabel('freelance')).toBe('Freelance');
        expect(employmentLabel('crew')).toBe('Crew');
        expect(employmentLabel(undefined)).toBeNull();
    });
});

describe('mappingChecks', () => {
    const project = { starts_on: '2027-01-04', ends_on: '2027-01-31' };
    const anna = { id: 'm-anna', name: 'Anna Berg', employment_type: 'fte', weekly_capacity: null };

    it('finds nothing for matched rows inside the project', () => {
        expect(mappingChecks([row()], [initialMapping(row())], [anna], project)).toEqual([]);
    });

    it('flags a person-like name that still goes to a role line, but not roles or freelancers', () => {
        const casey = row({
            row: 5,
            name: 'Casey (EP)',
            role: 'Producer',
            role_label: 'Producer',
            match: { ...unmatched.match },
        });
        const freelance = row({ ...casey, row: 6, name: 'Freelance' });
        const onsiteRole = row({ ...casey, row: 7, name: 'Producer (onsite days)' });
        const rows = [casey, freelance, onsiteRole, unmatched];
        const checks = mappingChecks(rows, rows.map(initialMapping), [anna], project);
        expect(checks.map((check) => `${check.code}:${check.row}`)).toEqual(['name_unresolved:5']);
        expect(checks[0]?.message).toBe(
            'Casey (EP): no one on the team matches, so it imports as a role line. Pick the person under "Goes to" if they are on the team.'
        );
        // Once a person is picked, the check is gone
        const picked: ImportRowMapping[] = rows.map(initialMapping);
        picked[0] = { kind: 'member', memberId: 'm-anna' };
        expect(mappingChecks(rows, picked, [anna], project)).toEqual([]);
    });

    it('adds up the rows of a person and flags weeks over their capacity', () => {
        const hours = row({ row: 2, weeks: { '2027-01-11': 30 * HOUR, '2027-01-18': 10 * HOUR } });
        const onsite = row({ row: 3, weeks: { '2027-01-11': 16 * HOUR } });
        const checks = mappingChecks(
            [hours, onsite],
            [initialMapping(hours), initialMapping(onsite)],
            [anna],
            project
        );
        expect(checks).toEqual([
            {
                level: 'warning',
                code: 'over_capacity',
                row: 2,
                message:
                    'Anna Berg is planned over their 40 h a week: 46 h in the week of 11 Jan. Their rows are added up.',
            },
        ]);
        expect(
            mappingChecks(
                [hours, onsite],
                [initialMapping(hours), initialMapping(onsite)],
                [{ ...anna, weekly_capacity: 50 * HOUR }],
                project
            )
        ).toEqual([]);
    });

    it('flags hours outside the project dates, skipped rows aside', () => {
        const early = row({ row: 4, weeks: { '2026-12-28': 4 * HOUR } });
        const late = row({ row: 9, weeks: { '2027-02-01': 4 * HOUR } });
        const rows = [early, late];
        const checks = mappingChecks(rows, rows.map(initialMapping), [anna], project);
        expect(checks.map((check) => check.code)).toEqual(['outside_project']);
        expect(checks[0]?.message).toBe(
            "Rows 4, 9 have hours outside the project's dates (from 4 Jan until 31 Jan). They are imported anyway."
        );
        expect(mappingChecks(rows, [{ kind: 'skip' }, { kind: 'skip' }], [anna], project)).toEqual(
            []
        );
    });
});

describe('monthlyBreakdown', () => {
    it('rolls weeks up into the month of their monday and totals the imported rows', () => {
        const first = row({ weeks: { '2027-01-25': 8 * HOUR, '2027-02-01': 4 * HOUR } });
        const second = row({ weeks: { '2027-02-08': 2 * HOUR } });
        const result = monthlyBreakdown([first, second], [initialMapping(first), { kind: 'skip' }]);
        expect(result.months).toEqual(['2027-01', '2027-02']);
        expect(result.perRow).toEqual([
            { '2027-01': 8 * HOUR, '2027-02': 4 * HOUR },
            { '2027-02': 2 * HOUR },
        ]);
        expect(result.totals).toEqual({ '2027-01': 8 * HOUR, '2027-02': 4 * HOUR });
    });
});
