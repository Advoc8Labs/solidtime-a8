import { describe, expect, it } from 'vitest';
import type { PlanDiffLine, PlanLine, ProjectPlan, PlanVersionSummary } from '@/packages/api/src';
import {
    diffWeeksSummary,
    formatDiffRow,
    formatSignedHours,
    formatSignedMoney,
    linesToFit,
    needsShiftDialog,
    needsWindowSaveAfterShift,
    planBannerState,
    planStatusLabel,
    planWindowChange,
    sortDiffRows,
    versionTitle,
    weekDelta,
    weekDeltaLabel,
    windowAfterShift,
} from './planVersions';

const H = 3600;

function version(
    number: number,
    totalSeconds: number,
    billable?: number | null
): PlanVersionSummary {
    return {
        id: `v${number}`,
        number,
        kind: number === 0 ? 'baseline' : 'change',
        reason: number === 0 ? null : 'Reason',
        client_signoff: 'not_needed',
        total_seconds: totalSeconds,
        ...(billable === undefined ? {} : { total_billable: billable, total_cost: null }),
        created_by_member_id: 'm',
        created_by_name: 'Maya',
        created_at: '2026-12-01T10:00:00Z',
    };
}

function line(id: string, total: number): PlanLine {
    return {
        id,
        project_id: 'p',
        member_id: 'm',
        member_name: 'Sam',
        member_is_placeholder: false,
        member_job_title: null,
        role_label: null,
        is_tentative: false,
        counts_as_tentative: false,
        note: null,
        sort_order: 0,
        total_seconds: total,
        weeks: total ? [{ week_start: '2026-12-07', seconds: total }] : [],
        created_at: null,
        updated_at: null,
    };
}

function plan(overrides: Partial<ProjectPlan> = {}): ProjectPlan {
    return {
        project: {
            id: 'p',
            name: 'P',
            is_billable: true,
            starts_on: '2026-11-02',
            ends_on: '2027-02-26',
            plan_status: 'estimate',
            approved_at: null,
        },
        weeks: [],
        lines: [line('a', 40 * H)],
        members: [],
        actuals: [],
        totals: { planned_seconds: 40 * H },
        latest_version: null,
        unsaved_change_count: null,
        ...overrides,
    };
}

function diffLine(overrides: Partial<PlanDiffLine>): PlanDiffLine {
    const fields = {
        member_id: 'm',
        member_name: 'Sam Okafor',
        role_label: null,
        is_tentative: false,
        note: null,
    };
    return {
        id: 'l1',
        change: 'changed',
        member_id: 'm',
        member_name: 'Sam Okafor',
        role_label: null,
        changed_fields: ['weeks'],
        seconds_before: 40 * H,
        seconds_after: 56 * H,
        seconds_delta: 16 * H,
        weeks: { '2026-12-14': 8 * H, '2026-12-07': 8 * H },
        before: fields,
        after: fields,
        ...overrides,
    };
}

describe('planStatusLabel', () => {
    it('labels each stage', () => {
        expect(planStatusLabel('none', null)).toBe('Draft');
        expect(planStatusLabel('estimate', null)).toBe('Estimate');
        expect(planStatusLabel('approved', { number: 2 })).toBe('Approved · v2');
        expect(planStatusLabel('approved', null)).toBe('Approved');
    });
});

describe('planBannerState', () => {
    const all = { canApprove: true, canPlan: true };

    it('offers approval before the first version', () => {
        expect(planBannerState(plan(), all)).toEqual({ kind: 'approve', status: 'estimate' });
    });

    it('hides approval without the permission or without lines', () => {
        expect(planBannerState(plan(), { canApprove: false, canPlan: true })).toEqual({
            kind: 'none',
        });
        expect(planBannerState(plan({ lines: [] }), all)).toEqual({ kind: 'none' });
    });

    it('shows unsaved changes after approval with deltas', () => {
        const state = planBannerState(
            plan({
                project: { ...plan().project, plan_status: 'approved' },
                latest_version: version(1, 30 * H, 100_00),
                unsaved_change_count: 3,
                totals: { planned_seconds: 40 * H, planned_billable: 150_00 },
            }),
            { canApprove: false, canPlan: true }
        );
        expect(state).toEqual({
            kind: 'changes',
            count: 3,
            versionNumber: 1,
            secondsDelta: 10 * H,
            billableDelta: 50_00,
            canSave: false,
            canDiscard: true,
        });
    });

    it('hides the banner when nothing changed, and money when a side has none', () => {
        const approved = {
            project: { ...plan().project, plan_status: 'approved' as const },
            latest_version: version(0, 40 * H),
        };
        expect(planBannerState(plan({ ...approved, unsaved_change_count: 0 }), all)).toEqual({
            kind: 'none',
        });
        const state = planBannerState(plan({ ...approved, unsaved_change_count: 1 }), all);
        expect(state).toMatchObject({ kind: 'changes', billableDelta: null, secondsDelta: 0 });
        expect(
            planBannerState(plan({ ...approved, unsaved_change_count: 1 }), {
                canApprove: false,
                canPlan: false,
            })
        ).toEqual({ kind: 'none' });
    });
});

describe('week delta and the dates-moved dialog', () => {
    it('counts weeks between the weeks of two dates', () => {
        expect(weekDelta('2026-11-02', '2026-11-16')).toBe(2);
        expect(weekDelta('2026-11-04', '2026-11-08')).toBe(0); // same ISO week
        expect(weekDelta('2026-11-08', '2026-11-09')).toBe(1); // sunday → monday
        expect(weekDelta('2026-11-16', '2026-11-02')).toBe(-2);
        expect(weekDelta('2026-12-28', '2027-01-04')).toBe(1);
        expect(weekDeltaLabel(2)).toBe('2 weeks later');
        expect(weekDeltaLabel(-1)).toBe('1 week earlier');
    });

    it('defaults to Shift when the start moved to another week', () => {
        const change = planWindowChange(plan().project, {
            starts_on: '2026-11-16',
            ends_on: '2027-03-12',
        });
        expect(change).toMatchObject({
            startChanged: true,
            endChanged: true,
            weeks: 2,
            canShift: true,
            canFit: true,
            defaultChoice: 'shift',
        });
    });

    it('defaults to Keep when only the end moved, and can not shift', () => {
        const change = planWindowChange(plan().project, { ends_on: '2027-03-12' });
        expect(change).toMatchObject({
            startChanged: false,
            endChanged: true,
            weeks: 0,
            canShift: false,
            defaultChoice: 'keep',
        });
    });

    it('can not shift or fit without dates', () => {
        const change = planWindowChange(plan().project, { starts_on: null, ends_on: null });
        expect(change).toMatchObject({ weeks: null, canShift: false, canFit: false });
    });

    it('asks only when the dates change on a plan with lines', () => {
        expect(needsShiftDialog(plan(), { starts_on: '2026-11-09' })).toBe(true);
        expect(
            needsShiftDialog(plan(), {
                starts_on: '2026-11-02',
                ends_on: '2027-02-26',
                plan_status: 'none',
            })
        ).toBe(false);
        expect(needsShiftDialog(plan({ lines: [] }), { starts_on: '2026-11-09' })).toBe(false);
    });

    it('saves the window after a shift only when it differs from the shifted one', () => {
        const project = plan().project;
        expect(windowAfterShift(project, 2)).toEqual({
            starts_on: '2026-11-16',
            ends_on: '2027-03-12',
        });
        expect(
            needsWindowSaveAfterShift(
                project,
                { starts_on: '2026-11-16', ends_on: '2027-03-12' },
                2
            )
        ).toBe(false);
        expect(
            needsWindowSaveAfterShift(
                project,
                { starts_on: '2026-11-18', ends_on: '2027-03-12' },
                2
            )
        ).toBe(true);
        expect(
            needsWindowSaveAfterShift(
                project,
                { starts_on: '2026-11-16', ends_on: '2027-03-12', plan_status: 'none' },
                2
            )
        ).toBe(true);
    });

    it('fits only lines with hours', () => {
        expect(linesToFit([line('a', 10 * H), line('b', 0)]).map((l) => l.id)).toEqual(['a']);
    });
});

describe('diff rows', () => {
    it('formats signed hours and money', () => {
        expect(formatSignedHours(16 * H)).toBe('+16 h');
        expect(formatSignedHours(-4.5 * H)).toBe('−4.5 h');
        expect(formatSignedHours(0)).toBe('0 h');
        expect(formatSignedMoney(-3960_00, (c) => `$${c / 100}`)).toBe('−$3960');
    });

    it('formats a changed line with its week deltas', () => {
        expect(formatDiffRow(diffLine({}))).toEqual({
            id: 'l1',
            change: 'changed',
            name: 'Sam Okafor',
            changeLabel: 'Hours',
            hours: '40 h → 56 h',
            delta: '+16 h',
            deltaSign: 1,
            weeks: 'Dec 7 +8 h, Dec 14 +8 h',
        });
    });

    it('describes moved hours, tentative flags and assignments', () => {
        const moved = formatDiffRow(
            diffLine({
                seconds_after: 40 * H,
                seconds_delta: 0,
                weeks: { '2026-11-30': -4 * H, '2026-12-21': 4 * H },
                changed_fields: ['weeks', 'is_tentative'],
                after: {
                    member_id: 'm',
                    member_name: 'Sam Okafor',
                    role_label: null,
                    is_tentative: true,
                    note: null,
                },
            })
        );
        expect(moved.changeLabel).toBe('Hours moved, marked tentative');
        expect(moved.delta).toBe('0 h');
        expect(moved.deltaSign).toBe(0);
        expect(moved.weeks).toBe('Nov 30 −4 h, Dec 21 +4 h');

        const assigned = formatDiffRow(
            diffLine({
                changed_fields: ['member_id', 'role_label'],
                before: {
                    member_id: null,
                    member_name: null,
                    role_label: 'Designer',
                    is_tentative: false,
                    note: null,
                },
                seconds_delta: 0,
                weeks: {},
            })
        );
        expect(assigned.name).toBe('Designer → Sam Okafor');
        expect(assigned.changeLabel).toBe('Person, role');
        expect(assigned.weeks).toBe('');
    });

    it('labels added and removed lines and sorts them', () => {
        const added = formatDiffRow(
            diffLine({
                id: 'x',
                change: 'added',
                before: null,
                seconds_before: 0,
                member_name: 'Zoe',
            })
        );
        const removed = formatDiffRow(
            diffLine({
                id: 'y',
                change: 'removed',
                after: null,
                seconds_after: 0,
                seconds_delta: -40 * H,
            })
        );
        expect(added.changeLabel).toBe('Added');
        expect(removed.changeLabel).toBe('Removed');
        expect(removed.delta).toBe('−40 h');
        const changed = formatDiffRow(diffLine({}));
        expect(sortDiffRows([removed, changed, added]).map((row) => row.change)).toEqual([
            'added',
            'changed',
            'removed',
        ]);
    });

    it('caps the week list', () => {
        expect(
            diffWeeksSummary(
                {
                    '2027-01-04': H,
                    '2027-01-11': H,
                    '2027-01-18': H,
                    '2027-01-25': H,
                    '2027-02-01': 0,
                },
                2
            )
        ).toBe('Jan 4 +1 h, Jan 11 +1 h, +2 more weeks');
    });

    it('titles versions', () => {
        expect(versionTitle({ number: 0, kind: 'baseline' })).toBe('Baseline · v0');
        expect(versionTitle({ number: 3, kind: 'change' })).toBe('Change 3 · v3');
    });
});
