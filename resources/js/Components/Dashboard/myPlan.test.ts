import { describe, expect, it } from 'vitest';
import type { MyResourcing, MyResourcingLine } from '@/packages/api/src';
import {
    comingUpBars,
    formatLineProgress,
    formatPlanHours,
    hasPlanContent,
    plannedProjectHints,
    progressPercent,
    sortPlanLines,
} from './myPlan';

const HOUR = 3600;

function line(overrides: Partial<MyResourcingLine> = {}): MyResourcingLine {
    const planned = overrides.planned_seconds ?? 16 * HOUR;
    const logged = overrides.logged_seconds ?? 12 * HOUR;
    return {
        allocation_id: 'a-1',
        project_id: 'p-1',
        project_name: 'Brand refresh',
        project_color: '#ef5350',
        client_name: null,
        planned_seconds: planned,
        logged_seconds: logged,
        left_seconds: Math.max(0, planned - logged),
        is_tentative: false,
        ...overrides,
    };
}

function plan(overrides: Partial<MyResourcing> = {}): MyResourcing {
    return {
        week_start: '2026-12-14',
        capacity_seconds: 40 * HOUR,
        lines: [],
        unplanned_logged_seconds: 0,
        coming_up: [
            { week_start: '2026-12-21', planned_seconds: 0, capacity_seconds: 40 * HOUR },
            { week_start: '2026-12-28', planned_seconds: 0, capacity_seconds: 40 * HOUR },
        ],
        ...overrides,
    };
}

describe('formatPlanHours', () => {
    it('shows whole hours without decimals', () => {
        expect(formatPlanHours(12 * HOUR)).toBe('12h');
    });
    it('shows one decimal for partial hours', () => {
        expect(formatPlanHours(1.5 * HOUR)).toBe('1.5h');
        expect(formatPlanHours(2 * HOUR + 59)).toBe('2h');
    });
    it('shows minutes under an hour and 0h for nothing', () => {
        expect(formatPlanHours(45 * 60)).toBe('45m');
        expect(formatPlanHours(10)).toBe('1m');
        expect(formatPlanHours(0)).toBe('0h');
        expect(formatPlanHours(-5)).toBe('0h');
    });
});

describe('formatLineProgress', () => {
    it('reads "logged of planned · left"', () => {
        expect(formatLineProgress(line())).toBe('12h of 16h · 4h left');
    });
});

describe('progressPercent', () => {
    it('is capped at 100 and handles nothing planned', () => {
        expect(progressPercent(12 * HOUR, 16 * HOUR)).toBe(75);
        expect(progressPercent(20 * HOUR, 16 * HOUR)).toBe(100);
        expect(progressPercent(0, 0)).toBe(0);
        expect(progressPercent(HOUR, 0)).toBe(100);
    });
});

describe('sortPlanLines', () => {
    it('sorts by time left, then planned time, then project name, without changing the input', () => {
        const lines = [
            line({ project_name: 'Zeta', planned_seconds: 4 * HOUR, logged_seconds: 0 }),
            line({ project_name: 'Done', planned_seconds: 2 * HOUR, logged_seconds: 3 * HOUR }),
            line({ project_name: 'Big', planned_seconds: 10 * HOUR, logged_seconds: 6 * HOUR }),
            line({ project_name: 'Alpha', planned_seconds: 4 * HOUR, logged_seconds: 0 }),
            line({ project_name: 'Most', planned_seconds: 6 * HOUR, logged_seconds: 0 }),
        ];
        expect(sortPlanLines(lines).map((l) => l.project_name)).toEqual([
            'Most',
            'Big',
            'Alpha',
            'Zeta',
            'Done',
        ]);
        expect(lines[0]!.project_name).toBe('Zeta');
    });
});

describe('hasPlanContent', () => {
    it('is false without data, lines or upcoming hours', () => {
        expect(hasPlanContent(undefined)).toBe(false);
        expect(hasPlanContent(plan())).toBe(false);
    });
    it('is true with lines this week or hours coming up', () => {
        expect(hasPlanContent(plan({ lines: [line()] }))).toBe(true);
        expect(
            hasPlanContent(
                plan({
                    coming_up: [
                        { week_start: '2026-12-21', planned_seconds: HOUR, capacity_seconds: 0 },
                    ],
                })
            )
        ).toBe(true);
    });
});

describe('plannedProjectHints', () => {
    it('lists the planned projects with time left, most left first', () => {
        const hints = plannedProjectHints(
            plan({
                lines: [
                    line({
                        project_id: 'p-1',
                        planned_seconds: 8 * HOUR,
                        logged_seconds: 7 * HOUR,
                    }),
                    line({ project_id: 'p-2', planned_seconds: 5 * HOUR, logged_seconds: 0 }),
                ],
            })
        );
        expect(hints).toEqual([
            { projectId: 'p-2', hint: '5h left' },
            { projectId: 'p-1', hint: '1h left' },
        ]);
    });
    it('is empty without data', () => {
        expect(plannedProjectHints(undefined)).toEqual([]);
        expect(plannedProjectHints(plan())).toEqual([]);
    });
});

describe('comingUpBars', () => {
    it('puts planned time and capacity on one scale', () => {
        const bars = comingUpBars([
            { week_start: '2026-12-21', planned_seconds: 20 * HOUR, capacity_seconds: 40 * HOUR },
            { week_start: '2026-12-28', planned_seconds: 50 * HOUR, capacity_seconds: 40 * HOUR },
        ]);
        expect(bars[0]).toMatchObject({
            plannedPercent: 40,
            capacityPercent: 80,
            overCapacity: false,
        });
        expect(bars[1]).toMatchObject({
            plannedPercent: 100,
            capacityPercent: 80,
            overCapacity: true,
        });
    });
    it('handles weeks without time or capacity', () => {
        expect(
            comingUpBars([{ week_start: '2026-12-21', planned_seconds: 0, capacity_seconds: 0 }])
        ).toEqual([
            {
                weekStart: '2026-12-21',
                plannedSeconds: 0,
                capacitySeconds: 0,
                plannedPercent: 0,
                capacityPercent: 0,
                overCapacity: false,
            },
        ]);
    });
});
