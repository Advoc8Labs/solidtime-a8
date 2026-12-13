import { describe, expect, it } from 'vitest';
import type {
    PlanTrackingAttentionItem,
    PlanTrackingKpis,
    PlanTrackingPerson,
} from '@/packages/api/src';
import {
    attentionKey,
    compareNotice,
    fixLabel,
    formatSignedHours,
    formatTrackingHours,
    kpiCards,
    moneyKpiCards,
    movedHours,
    personRows,
    planFixCall,
    splitSentence,
    trackingChartOption,
    variancePercent,
    varianceTone,
} from './planTracking';

const H = 3600;

function item(
    fix: PlanTrackingAttentionItem['fix'],
    overrides: Partial<PlanTrackingAttentionItem> = {}
): PlanTrackingAttentionItem {
    return {
        type: 'over_capacity',
        allocation_id: 'line-1',
        member_id: 'member-1',
        member_name: 'Maya Chen',
        role_label: null,
        weeks: ['2026-12-14'],
        detail: 'Over capacity in 1 week by 6h',
        fix,
        ...overrides,
    };
}

function person(overrides: Partial<PlanTrackingPerson> = {}): PlanTrackingPerson {
    return {
        allocation_id: 'line-1',
        member_id: 'member-1',
        name: 'Maya Chen',
        role_label: null,
        planned_total: 100 * H,
        planned_to_date: 40 * H,
        actual_to_date: 40 * H,
        variance: 0,
        status: 'on_track',
        ...overrides,
    };
}

describe('formatting', () => {
    it('formats hours with one decimal, separators and a real minus', () => {
        expect(formatTrackingHours(197 * H)).toBe('197 h');
        expect(formatTrackingHours(7.5 * H)).toBe('7.5 h');
        expect(formatTrackingHours(1195 * H)).toBe('1,195 h');
        expect(formatTrackingHours(-5 * H)).toBe('−5 h');
        expect(formatTrackingHours(0)).toBe('0 h');
        expect(formatTrackingHours(10)).toBe('0 h');
    });

    it('signs differences', () => {
        expect(formatSignedHours(12 * H)).toBe('+12 h');
        expect(formatSignedHours(-11 * H)).toBe('−11 h');
        expect(formatSignedHours(0)).toBe('0 h');
    });

    it('computes the variance percent, null without a plan', () => {
        expect(variancePercent(72, 60)).toBe(20);
        expect(variancePercent(35, 46)).toBe(-24);
        expect(variancePercent(5, 0)).toBeNull();
    });

    it('splits the status sentence', () => {
        expect(splitSentence('On track · 2 things need attention')).toEqual({
            status: 'On track',
            rest: '2 things need attention',
        });
        expect(splitSentence('Behind')).toEqual({ status: 'Behind', rest: null });
    });
});

describe('varianceTone', () => {
    it('uses the 85% / 115% thresholds', () => {
        expect(varianceTone(116, 100)).toBe('over');
        expect(varianceTone(115, 100)).toBe('neutral');
        expect(varianceTone(85, 100)).toBe('neutral');
        expect(varianceTone(84, 100)).toBe('under');
    });

    it('treats time without a plan as over, nothing at all as neutral', () => {
        expect(varianceTone(6 * H, 0)).toBe('over');
        expect(varianceTone(0, 0)).toBe('neutral');
    });
});

describe('compareNotice', () => {
    it('explains a fallback to the live plan', () => {
        expect(compareNotice('latest', 'live')).toBe(
            'No approved version yet, comparing with the live plan'
        );
        expect(compareNotice('baseline', 'live')).toBe(
            'No baseline yet, comparing with the live plan'
        );
        expect(compareNotice('latest', 'latest')).toBeNull();
        expect(compareNotice('live', 'live')).toBeNull();
    });
});

describe('kpiCards', () => {
    const kpis: PlanTrackingKpis = {
        plan_to_date_seconds: 195.5 * H,
        actual_to_date_seconds: 197 * H,
        total_plan_seconds: 1190 * H,
        remaining_seconds: 993 * H,
        projected_finish_seconds: 1195 * H,
    };

    it('builds the four cards', () => {
        const cards = kpiCards(kpis);
        expect(cards.map((card) => [card.title, card.value, card.sub])).toEqual([
            ['Plan to date', '195.5 h', 'of 1,190 h in the plan'],
            ['Actual to date', '197 h', '+1% vs plan to date'],
            ['Projected finish', '1,195 h', '5 h over the 1,190 h plan'],
            ['Remaining', '993 h', '17% of the plan used'],
        ]);
        expect(cards[2]!.tone).toBe('amber');
    });

    it('shows a negative remaining as over the plan, in red', () => {
        const cards = kpiCards({
            ...kpis,
            actual_to_date_seconds: 1200 * H,
            remaining_seconds: -10 * H,
            projected_finish_seconds: 1150 * H,
        });
        expect(cards[3]).toMatchObject({ value: '−10 h', sub: 'over the plan', tone: 'red' });
        expect(cards[2]!.sub).toBe('40 h under the 1,190 h plan');
        expect(cards[1]!.tone).toBe('amber');
    });

    it('handles an empty plan', () => {
        const cards = kpiCards({
            plan_to_date_seconds: 0,
            actual_to_date_seconds: 0,
            total_plan_seconds: 0,
            remaining_seconds: 0,
            projected_finish_seconds: 0,
        });
        expect(cards[1]!.sub).toBe('no time logged yet');
        expect(cards[2]!.sub).toBe('on the 0 h plan');
        expect(cards[3]!.sub).toBe('nothing planned yet');
    });

    it('adds the margin percent to the money cards', () => {
        const cards = moneyKpiCards({
            planned_billable: 100000,
            actual_billable: 20000,
            planned_cost: 50000,
            actual_cost: 9000,
            planned_billable_to_date: 0,
            planned_cost_to_date: 0,
            margin: 11000,
            planned_margin: 50000,
        });
        expect(cards.map((card) => [card.key, card.cents, card.percent])).toEqual([
            ['billable', 20000, null],
            ['cost', 9000, null],
            ['margin', 11000, 55],
        ]);
    });
});

describe('planFixCall', () => {
    it('maps upsert_cells to upsertPlanCells with the absolute cells', () => {
        const cells = [
            { allocation_id: 'line-1', week_start: '2026-12-14', seconds: 34 * H },
            { allocation_id: 'line-1', week_start: '2026-12-21', seconds: 6 * H },
        ];
        expect(planFixCall(item({ action: 'upsert_cells', params: { cells } }), 'p1')).toEqual({
            kind: 'upsert_cells',
            projectId: 'p1',
            body: { cells },
        });
    });

    it('rejects malformed cells', () => {
        expect(
            planFixCall(item({ action: 'upsert_cells', params: { cells: [{ x: 1 }] } }), 'p1')
        ).toBeNull();
        expect(planFixCall(item({ action: 'upsert_cells', params: {} }), 'p1')).toBeNull();
    });

    it('maps stretch to stretchAllocation on the item line', () => {
        expect(
            planFixCall(
                item(
                    { action: 'stretch', params: { ends_on: '2027-02-26' } },
                    { type: 'past_end' }
                ),
                'p1'
            )
        ).toEqual({ kind: 'stretch', allocationId: 'line-1', body: { ends_on: '2027-02-26' } });
        expect(
            planFixCall(
                item({
                    action: 'stretch',
                    params: { ends_on: '2027-02-26', starts_on: '2027-01-04' },
                }),
                'p1'
            )
        ).toMatchObject({ body: { ends_on: '2027-02-26', starts_on: '2027-01-04' } });
        expect(
            planFixCall(
                item(
                    { action: 'stretch', params: { ends_on: '2027-02-26' } },
                    { allocation_id: null }
                ),
                'p1'
            )
        ).toBeNull();
    });

    it('maps create_allocation to createAllocation on the project', () => {
        const fix = {
            action: 'create_allocation' as const,
            params: {
                member_id: 'member-9',
                total_seconds: 6 * H,
                starts_on: '2026-11-30',
                ends_on: '2026-12-13',
            },
        };
        expect(
            planFixCall(
                item(fix, { type: 'unplanned_time', allocation_id: null, member_id: 'member-9' }),
                'p1'
            )
        ).toEqual({
            kind: 'create_allocation',
            projectId: 'p1',
            body: fix.params,
        });
    });

    it('maps open_row_menu to the plan tab and find_someone to a Team view query', () => {
        expect(
            planFixCall(
                item({ action: 'open_row_menu', params: { allocation_id: 'line-7' } }),
                'p1'
            )
        ).toEqual({ kind: 'open_plan', allocationId: 'line-7' });
        expect(
            planFixCall(
                item(
                    {
                        action: 'find_someone',
                        params: { role_label: 'Designer', from: '2026-12-14', to: '2027-01-10' },
                    },
                    { type: 'unassigned_role', member_id: null, role_label: 'Designer' }
                ),
                'p1'
            )
        ).toEqual({
            kind: 'find_someone',
            query: '?role=Designer&from=2026-12-14&to=2027-01-10',
        });
    });
});

describe('fixLabel', () => {
    const line = {
        weeks: [
            { week_start: '2026-12-14', seconds: 40 * H },
            { week_start: '2026-12-21', seconds: 10 * H },
        ],
    };

    it('says how many hours move to the next week when the line is known', () => {
        const fix = {
            action: 'upsert_cells' as const,
            params: {
                cells: [
                    { allocation_id: 'line-1', week_start: '2026-12-14', seconds: 34 * H },
                    { allocation_id: 'line-1', week_start: '2026-12-21', seconds: 16 * H },
                ],
            },
        };
        expect(fixLabel(item(fix), line)).toBe('Move 6h to next week');
    });

    it('names the target week when it is not the next one, and later weeks for several', () => {
        const oneTarget = {
            action: 'upsert_cells' as const,
            params: {
                cells: [
                    { allocation_id: 'line-1', week_start: '2026-12-14', seconds: 32.5 * H },
                    { allocation_id: 'line-1', week_start: '2027-01-04', seconds: 7.5 * H },
                ],
            },
        };
        expect(fixLabel(item(oneTarget), line)).toBe('Move 7.5h to week of Jan 4');
        const twoTargets = {
            action: 'upsert_cells' as const,
            params: {
                cells: [
                    { allocation_id: 'line-1', week_start: '2026-12-14', seconds: 0 },
                    { allocation_id: 'line-1', week_start: '2026-12-21', seconds: 30 * H },
                    { allocation_id: 'line-1', week_start: '2026-12-28', seconds: 20 * H },
                ],
            },
        };
        expect(fixLabel(item(twoTargets), line)).toBe('Move 40h to later weeks');
    });

    it('falls back to a generic move without the line', () => {
        const fix = {
            action: 'upsert_cells' as const,
            params: {
                cells: [{ allocation_id: 'line-1', week_start: '2026-12-21', seconds: 6 * H }],
            },
        };
        expect(fixLabel(item(fix))).toBe('Move excess to a free week');
        expect(fixLabel(item(fix, { type: 'leave_conflict' }))).toBe('Move to the next week');
    });

    it('labels the other actions', () => {
        expect(fixLabel(item({ action: 'stretch', params: { ends_on: '2027-02-26' } }))).toBe(
            'Fit to end date'
        );
        expect(fixLabel(item({ action: 'create_allocation', params: {} }))).toBe('Add to plan');
        expect(fixLabel(item({ action: 'find_someone', params: {} }))).toBe('Find someone');
        expect(fixLabel(item({ action: 'open_row_menu', params: {} }))).toBe('Open in plan');
    });

    it('computes the moved hours from the deltas', () => {
        expect(
            movedHours(
                [
                    { allocation_id: 'a', week_start: '2026-12-14', seconds: 34 * H },
                    { allocation_id: 'a', week_start: '2026-12-21', seconds: 16 * H },
                ],
                line
            )
        ).toEqual({ seconds: 6 * H, targets: ['2026-12-21'], sources: ['2026-12-14'] });
        expect(movedHours([], line)).toBeNull();
        expect(movedHours([], null)).toBeNull();
    });
});

describe('personRows', () => {
    it('flags unplanned people and attaches their add-to-plan fix', () => {
        const add = item(
            { action: 'create_allocation', params: { member_id: 'member-9' } },
            { type: 'unplanned_time', allocation_id: null, member_id: 'member-9' }
        );
        const rows = personRows(
            [
                person({ role_label: 'AD' }),
                person({
                    allocation_id: null,
                    member_id: 'member-9',
                    name: 'Nina Park',
                    planned_total: 0,
                    planned_to_date: 0,
                    actual_to_date: 6 * H,
                    variance: 6 * H,
                    status: 'unplanned',
                }),
                person({
                    allocation_id: 'role-1',
                    member_id: null,
                    name: 'Designer',
                    role_label: 'Designer',
                }),
            ],
            [add]
        );
        expect(rows.map((row) => [row.label, row.isUnplanned, row.varianceTone])).toEqual([
            ['Maya Chen · AD', false, 'neutral'],
            ['Nina Park', true, 'over'],
            ['Designer', false, 'neutral'],
        ]);
        expect(rows[1]!.addFix).toBe(add);
        expect(rows[0]!.addFix).toBeNull();
        expect(attentionKey(add)).toBe('unplanned_time:member-9');
    });
});

describe('trackingChartOption', () => {
    const colors = {
        planned: 'grey',
        actual: 'blue',
        baseline: 'black',
        label: 'l',
        splitLine: 's',
        currentWeek: 'c',
    };
    const weeks = [
        {
            week_start: '2026-12-07',
            planned_seconds: 10 * H,
            actual_seconds: 8 * H,
            baseline_seconds: 9 * H,
        },
        {
            week_start: '2026-12-14',
            planned_seconds: 12 * H,
            actual_seconds: 3 * H,
            baseline_seconds: 12 * H,
        },
        {
            week_start: '2026-12-21',
            planned_seconds: 5 * H,
            actual_seconds: 0,
            baseline_seconds: 5 * H,
        },
    ];

    it('draws planned and actual bars, marks the current week, hides future actuals', () => {
        const option = trackingChartOption(weeks, '2026-12-14', false, colors);
        expect(option.xAxis.data).toEqual(['Dec 7', 'Dec 14', 'Dec 21']);
        expect(option.series).toHaveLength(2);
        expect(option.series[0]!.data).toEqual([10, 12, 5]);
        expect(option.series[1]!.data).toEqual([8, 3, null]);
        expect(JSON.stringify(option.series[0]!.markArea)).toContain('Dec 14');
    });

    it('adds the baseline line only when there is a baseline', () => {
        const option = trackingChartOption(weeks, '2026-12-14', true, colors);
        expect(option.series).toHaveLength(3);
        expect(option.series[2]).toMatchObject({
            name: 'Baseline',
            type: 'line',
            data: [9, 12, 5],
        });
    });
});
