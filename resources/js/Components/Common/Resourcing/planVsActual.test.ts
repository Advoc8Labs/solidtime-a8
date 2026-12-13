import { describe, expect, it } from 'vitest';
import type { PlanVsActualClient, PlanVsActualProject } from '@/packages/api/src';
import {
    buildPlanVsActualQuery,
    burnPercent,
    filterFlagged,
    formatHours,
    formatVariancePercent,
    groupByClient,
} from './planVsActual';

const H = 3600;

const figures = {
    planned_total_seconds: 100 * H,
    planned_seconds: 40 * H,
    actual_seconds: 50 * H,
    variance_seconds: 10 * H,
    variance_percent: 25,
    status: 'over' as const,
    flagged: true,
};

function project(id: string, clientId: string | null, flagged = true): PlanVsActualProject {
    return {
        project_id: id,
        name: id,
        color: '#000000',
        client_id: clientId,
        client_name: clientId,
        is_archived: false,
        is_billable: true,
        plan_status: 'approved',
        plan_source: 'baseline',
        version_number: 0,
        starts_on: null,
        ends_on: null,
        ...figures,
        flagged,
    };
}

function client(id: string | null): PlanVsActualClient {
    return {
        client_id: id,
        client_name: id,
        project_count: 1,
        flagged_project_count: 1,
        ...figures,
    };
}

describe('formatVariancePercent', () => {
    it('signs the variance', () => {
        expect(formatVariancePercent(12.5)).toBe('+12.5%');
        expect(formatVariancePercent(-8)).toBe('−8%');
        expect(formatVariancePercent(0)).toBe('0%');
        expect(formatVariancePercent(null)).toBe('–');
    });
});

describe('formatHours', () => {
    it('formats hours with an optional sign', () => {
        expect(formatHours(5400)).toBe('1.5 h');
        expect(formatHours(-3600, true)).toBe('−1 h');
        expect(formatHours(3600, true)).toBe('+1 h');
        expect(formatHours(0, true)).toBe('0 h');
    });
});

describe('buildPlanVsActualQuery', () => {
    it('only sends the filters that are set', () => {
        expect(
            buildPlanVsActualQuery({
                compare: 'latest',
                from: null,
                to: null,
                clientIds: [],
                includeArchived: false,
                includeWithoutPlan: true,
            })
        ).toEqual({ compare: 'latest', include_archived: 'false', include_without_plan: 'true' });
        expect(
            buildPlanVsActualQuery({
                compare: 'baseline',
                from: '2026-11-02',
                to: '2026-12-14',
                clientIds: ['client-a'],
                includeArchived: true,
                includeWithoutPlan: false,
            })
        ).toEqual({
            compare: 'baseline',
            from: '2026-11-02',
            to: '2026-12-14',
            client_ids: ['client-a'],
            include_archived: 'true',
            include_without_plan: 'false',
        });
    });
});

describe('groupByClient', () => {
    it('puts projects under their client in the order of the roll-up', () => {
        const groups = groupByClient(
            [client('b'), client(null)],
            [project('p1', null), project('p2', 'b'), project('p3', 'b')]
        );
        expect(groups.map((group) => group.projects.map((p) => p.project_id))).toEqual([
            ['p2', 'p3'],
            ['p1'],
        ]);
    });
});

describe('burnPercent and filterFlagged', () => {
    it('computes the share of the plan used', () => {
        expect(burnPercent(figures)).toBe(125);
        expect(burnPercent({ ...figures, planned_seconds: 0 })).toBeNull();
    });

    it('keeps only flagged rows when asked', () => {
        const rows = [project('a', null, true), project('b', null, false)];
        expect(filterFlagged(rows, true).map((row) => row.project_id)).toEqual(['a']);
        expect(filterFlagged(rows, false)).toHaveLength(2);
    });
});
