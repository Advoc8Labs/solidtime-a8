/**
 * A8: text for the reporting charts: hour values on the bar chart's axis, percentages in the
 * pie tooltip and a screen reader summary of what the charts show.
 */

/** Axis label for a number of seconds: whole hours, or one decimal below 10 h. */
export function axisHoursLabel(seconds: number): string {
    const hours = seconds / 3600;
    if (hours === 0) {
        return '0 h';
    }
    const rounded = hours < 10 ? Math.round(hours * 10) / 10 : Math.round(hours);
    return `${rounded} h`;
}

export type ChartSummaryRow = { label: string; value: string };

/** Rows for the screen reader table that goes with a chart. */
export function chartSummaryRows(
    labels: ReadonlyArray<string | null | undefined>,
    seconds: ReadonlyArray<number>,
    formatDuration: (seconds: number) => string
): ChartSummaryRow[] {
    return seconds.map((value, index) => ({
        label: labels[index] ?? '',
        value: formatDuration(value),
    }));
}

/** "Name: 2h 30min (25%)" for the pie chart tooltip. */
export function pieTooltipText(
    name: string,
    duration: string,
    percent: number | undefined
): string {
    const share = percent === undefined ? '' : ` (${Math.round(percent * 10) / 10}%)`;
    return `${name}: ${duration}${share}`;
}

/** Share of the total, rounded to a whole percent, for the screen reader table. */
export function shareOfTotal(value: number, total: number): string {
    if (total <= 0) {
        return '0%';
    }
    return `${Math.round((value / total) * 100)}%`;
}

/**
 * Accessible name of a chart with its figures: "Tracked time per date: 1.12.2026 2h, 2.12.2026 1h".
 * A text summary rather than a hidden table, because a table would repeat names that are already
 * shown on the page. Long lists are cut after `max` entries.
 */
export function chartAriaLabel(
    title: string,
    rows: ReadonlyArray<{ label: string; value: string; share?: string }>,
    max = 12
): string {
    if (rows.length === 0) {
        return `${title}: no data`;
    }
    const parts = rows
        .slice(0, max)
        .map((row) => `${row.label} ${row.value}${row.share ? ` (${row.share})` : ''}`);
    const rest = rows.length - max;
    return `${title}: ${parts.join(', ')}${rest > 0 ? `, and ${rest} more` : ''}`;
}
