import { getDayJsInstance } from '@/packages/ui/src/utils/time';

/**
 * A8: column sizes of the Timesheet grid. Upstream used a fixed ~1,400px grid, which hid the end of
 * the week behind a horizontal scroll on laptop screens. Every column now has a minimum that still
 * fits a "10h 30min" value and grows a little (the inputs are at most 80px wide); the project column takes what is
 * left and truncates long names. Weekend columns are a little narrower. The whole week fits from
 * about 920px of grid width (a 1280px screen with the sidebar), and below that the grid scrolls.
 */

export interface GridColumn {
    /** rem */
    min: number;
    /** rem, or null for "1fr" (project) / "auto" (total) */
    max: number | null;
}

export const PROJECT_COLUMN: GridColumn = { min: 14, max: null };
export const WEEKDAY_COLUMN: GridColumn = { min: 5.25, max: 6 };
export const WEEKEND_COLUMN: GridColumn = { min: 4.75, max: 5.5 };
export const TOTAL_COLUMN: GridColumn = { min: 5.5, max: null };
export const REMOVE_COLUMN_REM = 2;

export function isWeekend(date: string): boolean {
    const weekday = getDayJsInstance()(date).day();
    return weekday === 0 || weekday === 6;
}

function track(column: GridColumn): string {
    return `minmax(${column.min}rem, ${column.max === null ? '1fr' : `${column.max}rem`})`;
}

/** CSS grid-template-columns and the min-width (rem) below which the grid scrolls. */
export function timesheetGridLayout(weekDays: string[]): {
    gridTemplateColumns: string;
    minWidthRem: number;
} {
    const dayColumns = weekDays.map((day) => (isWeekend(day) ? WEEKEND_COLUMN : WEEKDAY_COLUMN));
    const columns = [
        track(PROJECT_COLUMN),
        ...dayColumns.map(track),
        `minmax(${TOTAL_COLUMN.min}rem, auto)`,
        `${REMOVE_COLUMN_REM}rem`,
    ];
    const minWidthRem =
        PROJECT_COLUMN.min +
        dayColumns.reduce((sum, column) => sum + column.min, 0) +
        TOTAL_COLUMN.min +
        REMOVE_COLUMN_REM;
    return { gridTemplateColumns: columns.join(' '), minWidthRem };
}
