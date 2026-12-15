import { describe, expect, it } from 'vitest';
import type { UtilizationMonth, UtilizationPerson, UtilizationReport } from '@/packages/api/src';
import {
    addMonths,
    blendedTarget,
    buildUtilizationQuery,
    cellClass,
    cellSummary,
    cellView,
    contractCapUsage,
    flagDescription,
    defaultKpiMonth,
    defaultMonthRange,
    figureRows,
    formatPercent,
    formatUtilizationHours,
    formatVariance,
    groupByDepartment,
    hasAnyCapacity,
    hasAnyTarget,
    maxOrNull,
    monthCount,
    monthLabel,
    monthOf,
    monthPhase,
    monthsBetween,
    normalizeMonthRange,
    pageMonthRange,
    projectActualSeconds,
    sortedFlags,
    sparkline,
    targetSourceLabel,
    tentativeLabel,
    totalsCellView,
    trendValues,
    utilizationKpis,
    utilizationToDate,
    utilizationTone,
} from './utilizationReport';

const H = 3600;

function month(overrides: Partial<UtilizationMonth> = {}): UtilizationMonth {
    return {
        capacity_seconds: 160 * H,
        target_seconds: 128 * H,
        planned_billable_seconds: 0,
        planned_internal_seconds: 0,
        planned_tentative_seconds: 0,
        actual_billable_seconds: 0,
        actual_non_billable_seconds: 0,
        actual_internal_seconds: 0,
        utilization: null,
        planned_utilization: null,
        variance: null,
        contract_cap_used_seconds: null,
        flags: [],
        ...overrides,
    };
}

function person(overrides: Partial<UtilizationPerson> = {}): UtilizationPerson {
    return {
        member_id: 'member-1',
        name: 'Sam Carter',
        job_title: 'Senior Designer',
        department: 'Creative',
        employment_type: 'fte',
        is_placeholder: false,
        target: 80,
        target_source: 'job_title',
        contract_cap: null,
        plan_accuracy: null,
        months: {},
        ...overrides,
    };
}

function report(overrides: Partial<UtilizationReport> = {}): UtilizationReport {
    return {
        months: ['2026-11', '2026-12', '2027-01'],
        current_month: '2026-12',
        people: [],
        totals: {},
        ...overrides,
    };
}

describe('months', () => {
    it('adds months across years', () => {
        expect(addMonths('2026-12', 1)).toBe('2027-01');
        expect(addMonths('2026-01', -1)).toBe('2025-12');
        expect(addMonths('2026-12', -15)).toBe('2025-09');
        expect(addMonths('2026-05', 0)).toBe('2026-05');
    });

    it('counts and lists months', () => {
        expect(monthCount('2026-09', '2027-02')).toBe(6);
        expect(monthCount('2026-09', '2026-08')).toBe(0);
        expect(monthsBetween('2026-11', '2027-01')).toEqual(['2026-11', '2026-12', '2027-01']);
    });

    it('builds the default range (current − 3 to current + 2)', () => {
        expect(defaultMonthRange('2026-12')).toEqual({ from: '2026-09', to: '2027-02' });
    });

    it('normalizes a range: to before from, and more than 25 months', () => {
        expect(normalizeMonthRange('2026-12', '2026-10')).toEqual({
            from: '2026-12',
            to: '2026-12',
        });
        expect(normalizeMonthRange('2025-01', '2027-06')).toEqual({
            from: '2025-01',
            to: '2027-01',
        });
        expect(normalizeMonthRange('2025-01', '2027-01')).toEqual({
            from: '2025-01',
            to: '2027-01',
        });
    });

    it('pages by the length of the range', () => {
        expect(pageMonthRange({ from: '2026-09', to: '2027-02' }, 1)).toEqual({
            from: '2027-03',
            to: '2027-08',
        });
        expect(pageMonthRange({ from: '2026-09', to: '2027-02' }, -1)).toEqual({
            from: '2026-03',
            to: '2026-08',
        });
    });

    it('knows past, current and future months', () => {
        expect(monthPhase('2026-11', '2026-12')).toBe('past');
        expect(monthPhase('2026-12', '2026-12')).toBe('current');
        expect(monthPhase('2027-01', '2026-12')).toBe('future');
    });

    it('formats months and reads the local month of a date', () => {
        expect(monthLabel('2026-12')).toBe('Dec 2026');
        expect(monthOf(new Date(2026, 0, 31))).toBe('2026-01');
    });
});

describe('formatting', () => {
    it('formats hours, percent and variance', () => {
        expect(formatUtilizationHours(7.5 * H)).toBe('7.5 h');
        expect(formatUtilizationHours(1195 * H)).toBe('1,195 h');
        expect(formatPercent(82)).toBe('82%');
        expect(formatPercent(null)).toBe('–');
        expect(formatVariance(4)).toBe('+4 pts');
        expect(formatVariance(-12)).toBe('−12 pts');
        expect(formatVariance(0)).toBe('0 pts');
        expect(formatVariance(null)).toBe('–');
    });

    it('labels tentative time only when there is some', () => {
        expect(tentativeLabel(0)).toBeNull();
        expect(tentativeLabel(10 * H)).toBe('+10 h tent.');
    });

    it('explains where a target comes from', () => {
        expect(targetSourceLabel(person({ target: null, target_source: null }))).toBe(
            'No target set'
        );
        expect(targetSourceLabel(person({ target_source: 'member' }))).toBe('80%: own target');
        expect(targetSourceLabel(person())).toBe('80%: default for the job title Senior Designer');
        expect(targetSourceLabel(person({ target_source: 'department' }))).toBe(
            '80%: default for the department Creative'
        );
        expect(
            targetSourceLabel(
                person({ target_source: 'employment_type', employment_type: 'freelance' })
            )
        ).toBe('80%: default for Freelance');
    });
});

describe('cell colours', () => {
    it('colours against the target', () => {
        expect(utilizationTone(80, 80)).toBe('green');
        expect(utilizationTone(95, 80)).toBe('green');
        expect(utilizationTone(79, 80)).toBe('amber');
        expect(utilizationTone(70, 80)).toBe('amber');
        expect(utilizationTone(69, 80)).toBe('red');
        expect(utilizationTone(50, null)).toBe('neutral');
        expect(utilizationTone(null, 80)).toBe('neutral');
        // A8: the amber band comes from the organization setting
        expect(utilizationTone(74, 80, 5)).toBe('red');
        expect(utilizationTone(75, 80, 5)).toBe('amber');
        expect(utilizationTone(79, 80, 0)).toBe('red');
    });

    it('shows actual in past months', () => {
        const view = cellView(month({ utilization: 60, planned_utilization: 90 }), 'past', 80);
        expect(view).toMatchObject({ main: 60, planned: null, isPlanned: false, tone: 'red' });
    });

    it('shows planned, lighter, in future months', () => {
        const view = cellView(
            month({ utilization: null, planned_utilization: 75, planned_tentative_seconds: 8 * H }),
            'future',
            80
        );
        expect(view).toMatchObject({
            main: 75,
            isPlanned: true,
            tone: 'amber',
            tentative: '+8 h tent.',
        });
        expect(cellClass(view)).toContain('bg-amber-500/10');
    });

    it('shows utilization to date and plan in the current month, coloured by the figure to date', () => {
        const view = cellView(
            month({ utilization: 41, utilization_to_date: 62, planned_utilization: 85 }),
            'current',
            80
        );
        expect(view).toMatchObject({
            main: 62,
            fullMonth: 41,
            planned: 85,
            isPlanned: false,
            tone: 'red',
        });
        expect(cellClass(view)).toContain('bg-red-500/25');
        expect(cellSummary(view)).toBe('Utilized 62% to date · 41% of full month');
        const onTarget = cellView(
            month({ utilization: 50, utilization_to_date: 81, planned_utilization: 20 }),
            'current',
            80
        );
        expect(onTarget.tone).toBe('green');
    });

    it('falls back to the full-month figure without a figure to date', () => {
        expect(utilizationToDate(month({ utilization: 40 }))).toBe(40);
        expect(utilizationToDate(month({ utilization: 40, utilization_to_date: null }))).toBeNull();
        expect(utilizationToDate(undefined)).toBeNull();
        const view = cellView(month({ utilization: 40 }), 'current', 80);
        expect(view).toMatchObject({ main: 40, fullMonth: 40 });
    });

    it('summarises past and planned cells with one figure', () => {
        expect(cellSummary(cellView(month({ utilization: 70 }), 'past', 80))).toBe('Utilized 70%');
        expect(cellSummary(cellView(month({ planned_utilization: 60 }), 'future', 80))).toBe(
            'Planned 60%'
        );
    });

    it('describes the under target flag with the amber band of the organization', () => {
        expect(flagDescription('under_target', 5)).toBe(
            'Completed month, more than 5 points under target.'
        );
        expect(flagDescription('under_target')).toBe(
            'Completed month, more than 10 points under target.'
        );
        expect(flagDescription('bench', 5)).toContain('10 points');
    });

    it('is neutral for a missing month', () => {
        expect(cellView(undefined, 'past', 80)).toMatchObject({ main: null, tone: 'neutral' });
    });

    it('takes the larger value ignoring nulls', () => {
        expect(maxOrNull(null, null)).toBeNull();
        expect(maxOrNull(3, null)).toBe(3);
        expect(maxOrNull(undefined, 4)).toBe(4);
        expect(maxOrNull(3, 4)).toBe(4);
    });

    it('sorts known flags and drops unknown ones', () => {
        expect(sortedFlags(['off_plan', 'unknown', 'cap_over', 'under_target'])).toEqual([
            'cap_over',
            'under_target',
            'off_plan',
        ]);
    });
});

describe('grouping and empty states', () => {
    it('groups by department in API order with people without department last', () => {
        const groups = groupByDepartment([
            person({ member_id: 'a', department: null }),
            person({ member_id: 'b', department: 'Creative' }),
            person({ member_id: 'c', department: 'creative ' }),
            person({ member_id: 'd', department: 'Strategy' }),
        ]);
        expect(groups.map((group) => group.label)).toEqual([
            'Creative',
            'Strategy',
            'No department',
        ]);
        expect(groups[0]?.people.map((p) => p.member_id)).toEqual(['b', 'c']);
    });

    it('detects missing targets and capacity', () => {
        expect(hasAnyTarget([person({ target: null })])).toBe(false);
        expect(hasAnyTarget([person({ target: null }), person()])).toBe(true);
        expect(
            hasAnyCapacity([person({ months: { '2026-12': month({ capacity_seconds: 0 }) } })])
        ).toBe(false);
        expect(hasAnyCapacity([person({ months: { '2026-12': month() } })])).toBe(true);
    });
});

describe('KPIs', () => {
    const people = [
        person({
            member_id: 'a',
            target: 80,
            months: {
                '2026-12': month({
                    capacity_seconds: 100 * H,
                    target_seconds: 80 * H,
                    utilization: 50,
                    utilization_to_date: 79,
                    planned_utilization: 90,
                }),
                '2027-01': month({ flags: ['bench'], planned_utilization: 40 }),
            },
        }),
        person({
            member_id: 'b',
            target: 60,
            months: {
                '2026-12': month({
                    capacity_seconds: 300 * H,
                    target_seconds: 180 * H,
                    utilization: 40,
                    utilization_to_date: 70,
                    planned_utilization: 70,
                }),
                '2027-01': month({ planned_utilization: 70 }),
            },
        }),
        person({
            member_id: 'c',
            target: null,
            target_source: null,
            months: {
                '2026-12': month({
                    capacity_seconds: 100 * H,
                    target_seconds: null,
                    utilization: 10,
                }),
            },
        }),
    ];

    it('blends the targets of the people with a target by capacity', () => {
        // (80 + 180) / (100 + 300) = 65%
        expect(blendedTarget(people, '2026-12')).toBe(65);
        expect(blendedTarget([person({ target: null })], '2026-12')).toBeNull();
    });

    it('aggregates the selected month', () => {
        const kpis = utilizationKpis(
            report({
                people,
                totals: {
                    '2026-12': month({
                        utilization: 40,
                        utilization_to_date: 66,
                        planned_utilization: 70,
                        actual_billable_seconds: 290 * H,
                        actual_internal_seconds: 12 * H,
                        planned_billable_seconds: 400 * H,
                    }),
                },
            }),
            '2026-12'
        );
        // Under target counts anyone below their own target by any amount: a (79% to date < 80%), not b (70% ≥ 60%)
        expect(kpis).toMatchObject({
            phase: 'current',
            utilization: 66,
            fullMonthUtilization: 40,
            plannedUtilization: 70,
            blendedTarget: 65,
            tone: 'green',
            billableSeconds: 290 * H,
            internalSeconds: 12 * H,
            peopleWithTarget: 2,
            peopleUnderTarget: 1,
            benchNextMonth: 1,
            nextMonth: '2027-01',
        });
    });

    it('uses planned figures in future months and has no bench count past the range', () => {
        const kpis = utilizationKpis(
            report({
                people,
                totals: {
                    '2027-01': month({
                        utilization: null,
                        planned_utilization: 62,
                        planned_billable_seconds: 200 * H,
                        planned_internal_seconds: 5 * H,
                    }),
                },
            }),
            '2027-01'
        );
        expect(kpis).toMatchObject({
            phase: 'future',
            utilization: 62,
            fullMonthUtilization: null,
            plannedUtilization: null,
            billableSeconds: 200 * H,
            internalSeconds: 5 * H,
            peopleUnderTarget: 1,
            benchNextMonth: null,
        });
    });

    it('defaults to the current month, else the last month before it', () => {
        expect(defaultKpiMonth(['2026-11', '2026-12'], '2026-12')).toBe('2026-12');
        expect(defaultKpiMonth(['2026-09', '2026-10'], '2026-12')).toBe('2026-10');
        expect(defaultKpiMonth(['2027-03', '2027-04'], '2026-12')).toBe('2027-03');
        expect(defaultKpiMonth([], '2026-12')).toBeNull();
    });

    it('colours the totals row against the blended target', () => {
        const view = totalsCellView(
            report({ people, totals: { '2026-11': month({ utilization: 60 }) } }),
            '2026-11'
        );
        // No one has figures for 2026-11, so there is no blended target
        expect(view.tone).toBe('neutral');
        const current = totalsCellView(
            report({
                people,
                totals: {
                    '2026-12': month({
                        utilization: 40,
                        utilization_to_date: 60,
                        planned_utilization: 50,
                    }),
                },
            }),
            '2026-12'
        );
        expect(current).toMatchObject({ main: 60, fullMonth: 40, tone: 'amber' });
    });
});

describe('contract cap', () => {
    it('is null without a cap', () => {
        expect(contractCapUsage(person(), ['2026-12'], '2026-12')).toBeNull();
    });

    it('uses the current month and colours by usage', () => {
        const usage = contractCapUsage(
            person({
                contract_cap: { seconds: 100 * H, period: 'month' },
                months: { '2026-12': month({ contract_cap_used_seconds: 95 * H }) },
            }),
            ['2026-11', '2026-12'],
            '2026-12'
        );
        expect(usage).toMatchObject({
            month: '2026-12',
            percent: 95,
            barPercent: 95,
            tone: 'amber',
        });
        expect(usage?.label).toBe('95 h of 100 h cap in Dec 2026');
    });

    it('caps the bar at 100% and uses the last past month when the current one is not shown', () => {
        const usage = contractCapUsage(
            person({
                contract_cap: { seconds: 100 * H, period: 'contract' },
                months: { '2026-10': month({ contract_cap_used_seconds: 120 * H }) },
            }),
            ['2026-09', '2026-10'],
            '2026-12'
        );
        expect(usage).toMatchObject({
            month: '2026-10',
            percent: 120,
            barPercent: 100,
            tone: 'red',
        });
        expect(usage?.label).toBe('120 h of 100 h cap of the contract');
    });
});

describe('sparkline', () => {
    it('takes actual for past and current months and planned for future ones', () => {
        const values = trendValues(
            person({
                months: {
                    '2026-11': month({ utilization: 70, planned_utilization: 90 }),
                    '2026-12': month({
                        utilization: 40,
                        utilization_to_date: 55,
                        planned_utilization: 80,
                    }),
                    '2027-01': month({ utilization: null, planned_utilization: 60 }),
                },
            }),
            ['2026-10', '2026-11', '2026-12', '2027-01'],
            '2026-12'
        );
        expect(values).toEqual([null, 70, 55, 60]);
    });

    it('draws a line on a 0–100 scale with a target line', () => {
        const line = sparkline([0, 100], 50, 64, 18, 2);
        expect(line.segments).toEqual(['2,16 62,2']);
        expect(line.targetY).toBe(9);
        expect(line.dots).toEqual([]);
    });

    it('breaks the line at missing values and keeps single points as dots', () => {
        const line = sparkline([50, null, 50, 50], null, 64, 18, 2);
        expect(line.segments).toHaveLength(1);
        expect(line.dots).toEqual([{ x: 2, y: 9 }]);
        expect(line.targetY).toBeNull();
    });

    it('scales up when a value is over 100%', () => {
        const line = sparkline([200], 80, 64, 18, 2);
        expect(line.dots).toEqual([{ x: 32, y: 2 }]);
    });
});

describe('query and side panel', () => {
    const filters = { department: 'Creative', type: 'freelance' as const, placeholders: false };

    it('sends the filters for people who see everyone', () => {
        expect(buildUtilizationQuery({ from: '2026-09', to: '2027-02' }, filters, null)).toEqual({
            from: '2026-09',
            to: '2027-02',
            include_placeholders: 'false',
            department: 'Creative',
            type: 'freelance',
        });
        expect(
            buildUtilizationQuery(
                { from: '2026-09', to: '2027-02' },
                { department: null, type: null, placeholders: true },
                null
            )
        ).toEqual({ from: '2026-09', to: '2027-02', include_placeholders: 'true' });
    });

    it('asks only for the own row with view:own', () => {
        expect(buildUtilizationQuery({ from: '2026-09', to: '2027-02' }, filters, 'me')).toEqual({
            from: '2026-09',
            to: '2027-02',
            member_id: 'me',
        });
    });

    it('lists the month figures', () => {
        const rows = figureRows(
            month({ actual_billable_seconds: 120 * H, utilization: 75, variance: -5 })
        );
        const byKey = Object.fromEntries(rows.map((row) => [row.key, row.value]));
        expect(byKey).toMatchObject({
            capacity: '160 h',
            target: '128 h',
            actual_billable: '120 h',
            utilization: '75%',
            variance: '−5 pts',
        });
        expect(
            figureRows(month({ target_seconds: null })).find((r) => r.key === 'target')?.value
        ).toBe('–');
        expect(rows.some((row) => row.key === 'utilization_to_date')).toBe(false);
    });

    it('adds the figures to date in the current month', () => {
        const rows = figureRows(
            month({
                capacity_seconds: 184 * H,
                capacity_to_date_seconds: 96 * H,
                utilization: 33,
                utilization_to_date: 63,
                variance: -47,
                variance_to_date: -17,
            }),
            'current'
        );
        const byKey = Object.fromEntries(rows.map((row) => [row.key, row.value]));
        expect(byKey).toMatchObject({
            capacity: '184 h',
            capacity_to_date: '96 h',
            utilization_to_date: '63%',
            variance_to_date: '−17 pts',
            utilization: '33%',
            variance: '−47 pts',
        });
        expect(rows.find((row) => row.key === 'utilization')?.label).toBe(
            'Utilization (full month)'
        );
    });

    it('sums the tracked time of a project', () => {
        expect(
            projectActualSeconds({
                actual_billable_seconds: 1,
                actual_non_billable_seconds: 2,
                actual_internal_seconds: 3,
            })
        ).toBe(6);
    });
});
