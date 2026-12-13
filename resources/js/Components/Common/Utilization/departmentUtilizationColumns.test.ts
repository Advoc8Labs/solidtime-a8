import { describe, expect, it } from 'vitest';
import type { UtilizationSummaryFigures, UtilizationSummaryRow } from '@/packages/api/src';
import {
    DEPARTMENT_UTILIZATION_COLUMNS,
    cellText,
    convertPeriod,
    periodLabel,
    periodOptions,
    quarterOf,
    toCsv,
    visibleColumns,
    type DepartmentRow,
} from './departmentUtilizationColumns';

const H = 3600;

function figures(overrides: Partial<UtilizationSummaryFigures> = {}): UtilizationSummaryFigures {
    return {
        capacity_seconds: 160 * H,
        billable_seconds: 120 * H,
        non_billable_seconds: 30 * H,
        internal_seconds: 10 * H,
        tracked_seconds: 150 * H,
        planned_billable_seconds: 128 * H,
        utilization: 75,
        target: 80,
        variance: -5,
        band: 'amber',
        ...overrides,
    };
}

function person(overrides: Partial<UtilizationSummaryRow> = {}): UtilizationSummaryRow {
    return {
        member_id: 'member-1',
        name: 'Maya Chen',
        job_title: 'Designer',
        department: 'Studio',
        employment_type: 'fte',
        is_placeholder: false,
        target_source: 'department',
        ...figures(),
        ...overrides,
    };
}

const money = (cents: number) => `$${(cents / 100).toFixed(2)}`;

describe('visibleColumns', () => {
    it('hides the money columns without money', () => {
        const keys = visibleColumns(false).map((column) => column.key);
        expect(keys).toEqual([
            'name',
            'department',
            'type',
            'capacity',
            'billable',
            'non_billable',
            'utilization',
            'target',
            'variance',
        ]);
        expect(visibleColumns(true)).toHaveLength(DEPARTMENT_UTILIZATION_COLUMNS.length);
    });
});

describe('cellText', () => {
    const column = (key: string) => DEPARTMENT_UTILIZATION_COLUMNS.find((c) => c.key === key)!;
    const row: DepartmentRow = { ...person(), kind: 'person' };

    it('formats hours, percent, points and text', () => {
        expect(cellText(column('name'), row, money)).toBe('Maya Chen');
        expect(cellText(column('type'), row, money)).toBe('FTE');
        expect(cellText(column('capacity'), row, money)).toBe('160');
        expect(cellText(column('utilization'), row, money)).toBe('75%');
        expect(cellText(column('variance'), row, money)).toBe('−5 pts');
    });

    it('shows a dash for missing values and labels the totals row', () => {
        const totals: DepartmentRow = {
            ...figures({ target: null, variance: null }),
            kind: 'totals',
        };
        expect(cellText(column('name'), totals, money)).toBe('Total');
        expect(cellText(column('department'), totals, money)).toBe('–');
        expect(cellText(column('target'), totals, money)).toBe('–');
        expect(cellText(column('revenue'), totals, money)).toBe('–');
    });

    it('formats money through the given formatter', () => {
        const withMoney: DepartmentRow = {
            ...person({ money: { revenue: 1250000, cost: 600000, margin: 650000 } }),
            kind: 'person',
        };
        expect(cellText(column('margin'), withMoney, money)).toBe('$6500.00');
    });
});

describe('toCsv', () => {
    it('writes the visible columns, one line per person and the totals', () => {
        const csv = toCsv(
            [person({ name: 'Smith, Jo', department: null })],
            figures(),
            visibleColumns(true)
        );
        const lines = csv.trim().split('\n');
        expect(lines[0]).toBe(
            'Name,Department,Type,Capacity (h),Billable (h),Non-billable (h),Utilization %,Target %,Variance (pts),Revenue,Cost,Margin'
        );
        expect(lines[1]).toBe('"Smith, Jo",,FTE,160,120,30,75,80,-5,,,');
        expect(lines[2]).toBe('Total,,,160,120,30,75,80,-5,,,');
    });
});

describe('periods', () => {
    it('labels months and quarters', () => {
        expect(periodLabel('2026-11')).toBe('Nov 2026');
        expect(periodLabel('2026-Q4')).toBe('Q4 2026');
        expect(quarterOf('2026-01')).toBe('2026-Q1');
        expect(quarterOf('2026-12')).toBe('2026-Q4');
    });

    it('offers months and quarters, newest first', () => {
        const months = periodOptions('month', '2026-12');
        expect(months[0]).toBe('2027-03');
        expect(months).toContain('2024-12');
        const quarters = periodOptions('quarter', '2026-12');
        expect(quarters[0]).toBe('2027-Q1');
        expect(quarters).toContain('2026-Q4');
        expect(new Set(quarters).size).toBe(quarters.length);
    });

    it('converts between a month and a quarter', () => {
        expect(convertPeriod('2026-11', 'quarter', '2026-12')).toBe('2026-Q4');
        expect(convertPeriod('2026-Q4', 'month', '2026-12')).toBe('2026-12');
        expect(convertPeriod('2026-Q2', 'month', '2026-12')).toBe('2026-06');
        expect(convertPeriod('2026-Q2', 'quarter', '2026-12')).toBe('2026-Q2');
    });
});
