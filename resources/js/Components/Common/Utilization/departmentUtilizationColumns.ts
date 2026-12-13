// A8: department utilization (Reporting → Departments).
//
// =============================================================================================
//  MATCH THE 2024 LEADERSHIP SHEET HERE
// =============================================================================================
//  DEPARTMENT_UTILIZATION_COLUMNS below decides which columns the table shows, in which order,
//  with which header, and the CSV export uses exactly the same list. To line the view up with
//  the 2024 sheet leadership uses, only edit that array:
//    - reorder the entries to the sheet's column order,
//    - rename `header` to the sheet's header text,
//    - remove columns the sheet does not have, or add one with a new `value` function.
//  Every figure the API returns for a person is on `UtilizationSummaryRow` (and on the totals
//  row as `UtilizationSummaryFigures`): capacity_seconds, billable_seconds, non_billable_seconds,
//  internal_seconds, tracked_seconds, planned_billable_seconds, utilization, target, variance,
//  band, and money (revenue, cost, margin in cents) for people who can see costs.
//  Mark a column `money: true` to hide it from people without the cost permission.
// =============================================================================================

import type {
    MemberEmploymentType,
    UtilizationBand,
    UtilizationSummaryFigures,
    UtilizationSummaryRow,
} from '@/packages/api/src';
import {
    addMonths,
    employmentTypeLabel,
    formatPercent,
    formatVariance,
    monthLabel,
} from '@/Components/Common/Resourcing/utilizationReport';

/** A person row, or the totals row (no name, department or type). */
export type DepartmentRow =
    (UtilizationSummaryRow & { kind: 'person' }) | (UtilizationSummaryFigures & { kind: 'totals' });

export type ColumnFormat = 'text' | 'hours' | 'percent' | 'points' | 'money';

export type DepartmentColumn = {
    /** Stable key, also used as the test id of the cell */
    key: string;
    /** Header in the table and the CSV */
    header: string;
    format: ColumnFormat;
    /** Only shown with the cost permission */
    money?: boolean;
    /** Whether the band colour of the row applies to this cell */
    banded?: boolean;
    /** The raw value: seconds for hours, cents for money, a number for percent and points */
    value: (row: DepartmentRow) => string | number | null;
};

function personField<T>(row: DepartmentRow, read: (row: UtilizationSummaryRow) => T): T | null {
    return row.kind === 'person' ? read(row) : null;
}

export const DEPARTMENT_UTILIZATION_COLUMNS: DepartmentColumn[] = [
    {
        key: 'name',
        header: 'Name',
        format: 'text',
        value: (row) => (row.kind === 'person' ? row.name : 'Total'),
    },
    {
        key: 'department',
        header: 'Department',
        format: 'text',
        value: (row) => personField(row, (person) => person.department),
    },
    {
        key: 'type',
        header: 'Type',
        format: 'text',
        value: (row) =>
            personField(row, (person) =>
                employmentTypeLabel(person.employment_type as MemberEmploymentType)
            ),
    },
    {
        key: 'capacity',
        header: 'Capacity (h)',
        format: 'hours',
        value: (row) => row.capacity_seconds,
    },
    {
        key: 'billable',
        header: 'Billable (h)',
        format: 'hours',
        value: (row) => row.billable_seconds,
    },
    {
        key: 'non_billable',
        header: 'Non-billable (h)',
        format: 'hours',
        value: (row) => row.non_billable_seconds,
    },
    {
        key: 'utilization',
        header: 'Utilization %',
        format: 'percent',
        banded: true,
        value: (row) => row.utilization,
    },
    {
        key: 'target',
        header: 'Target %',
        format: 'percent',
        value: (row) => row.target,
    },
    {
        key: 'variance',
        header: 'Variance (pts)',
        format: 'points',
        banded: true,
        value: (row) => row.variance,
    },
    {
        key: 'revenue',
        header: 'Revenue',
        format: 'money',
        money: true,
        value: (row) => row.money?.revenue ?? null,
    },
    {
        key: 'cost',
        header: 'Cost',
        format: 'money',
        money: true,
        value: (row) => row.money?.cost ?? null,
    },
    {
        key: 'margin',
        header: 'Margin',
        format: 'money',
        money: true,
        value: (row) => row.money?.margin ?? null,
    },
];

/** The columns to show: money columns only with the cost permission and money switched on. */
export function visibleColumns(
    showMoney: boolean,
    columns: DepartmentColumn[] = DEPARTMENT_UTILIZATION_COLUMNS
): DepartmentColumn[] {
    return columns.filter((column) => showMoney || !column.money);
}

/** Hours with one decimal, without unit ("12.5"), for the table and the CSV. */
export function hoursValue(seconds: number): string {
    const hours = Math.round((seconds / 3600) * 10) / 10;
    return hours.toLocaleString('en-US', { maximumFractionDigits: 1, useGrouping: false });
}

/** Text of a cell in the table. Money goes through `formatMoney` (organization currency format). */
export function cellText(
    column: DepartmentColumn,
    row: DepartmentRow,
    formatMoney: (cents: number) => string
): string {
    const value = column.value(row);
    if (value === null || value === undefined || value === '') {
        return '–';
    }
    switch (column.format) {
        case 'hours':
            return hoursValue(Number(value));
        case 'percent':
            return formatPercent(Number(value));
        case 'points':
            return formatVariance(Number(value));
        case 'money':
            return formatMoney(Number(value));
        default:
            return String(value);
    }
}

/** Raw value of a cell in the CSV: hours as decimals, money as amounts (cents ÷ 100), no units. */
export function csvValue(column: DepartmentColumn, row: DepartmentRow): string {
    const value = column.value(row);
    if (value === null || value === undefined) {
        return '';
    }
    switch (column.format) {
        case 'hours':
            return hoursValue(Number(value));
        case 'money':
            return (Number(value) / 100).toFixed(2);
        default:
            return String(value);
    }
}

function csvEscape(text: string): string {
    return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

/** CSV with the same columns as the table: a header line, one line per person, the totals last. */
export function toCsv(
    people: UtilizationSummaryRow[],
    totals: UtilizationSummaryFigures | null,
    columns: DepartmentColumn[]
): string {
    const rows: DepartmentRow[] = people.map((person) => ({ ...person, kind: 'person' }));
    if (totals) {
        rows.push({ ...totals, kind: 'totals' });
    }
    const lines = [columns.map((column) => csvEscape(column.header)).join(',')];
    for (const row of rows) {
        lines.push(columns.map((column) => csvEscape(csvValue(column, row))).join(','));
    }
    return lines.join('\n') + '\n';
}

// ---------------------------------------------------------------------------------------------
// Bands and periods
// ---------------------------------------------------------------------------------------------

/** Background of a banded cell: green at or above target, amber within the amber points, red further under. */
export const BAND_CELL_CLASS: Record<UtilizationBand, string> = {
    green: 'bg-green-500/25 text-text-primary',
    amber: 'bg-amber-500/25 text-text-primary',
    red: 'bg-red-500/25 text-text-primary',
    none: '',
};

export type PeriodType = 'month' | 'quarter';

/** "2026-Q4" for a `YYYY-MM` month. */
export function quarterOf(month: string): string {
    const [year, monthNumber] = month.split('-').map(Number);
    return `${year}-Q${Math.floor(((monthNumber ?? 1) - 1) / 3) + 1}`;
}

/** "Nov 2026" or "Q4 2026". */
export function periodLabel(period: string): string {
    const quarter = /^(\d{4})-Q([1-4])$/.exec(period);
    if (quarter) {
        return `Q${quarter[2]} ${quarter[1]}`;
    }
    return monthLabel(period);
}

/** The periods offered in the picker, newest first: two years back and a quarter ahead. */
export function periodOptions(type: PeriodType, currentMonth: string): string[] {
    const months: string[] = [];
    for (let offset = 3; offset >= -24; offset--) {
        months.push(addMonths(currentMonth, offset));
    }
    if (type === 'month') {
        return months;
    }
    return [...new Set(months.map(quarterOf))];
}

/** The same period in the other type: the quarter of a month, the current (or last) month of a quarter. */
export function convertPeriod(period: string, type: PeriodType, currentMonth: string): string {
    const isQuarter = /^\d{4}-Q[1-4]$/.test(period);
    if (type === 'quarter') {
        return isQuarter ? period : quarterOf(period);
    }
    if (!isQuarter) {
        return period;
    }
    if (quarterOf(currentMonth) === period) {
        return currentMonth;
    }
    const [year, quarter] = period.split('-Q').map(Number);
    return `${year}-${String((quarter ?? 1) * 3).padStart(2, '0')}`;
}
