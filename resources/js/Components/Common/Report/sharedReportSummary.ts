import { formatDate, getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { DateFormat } from '@/packages/ui/src/utils/time';

/**
 * A8: Header text for the public shared report page: the saved date range and a short
 * summary of the saved filters, so a viewer knows what the report covers.
 */

export const SHARED_REPORT_UNAVAILABLE =
    'This report link has expired or was turned off. Ask the person who shared it for a new link.';

export const SHARED_REPORT_EMPTY = "No time entries in this report's date range and filters.";

export type SharedReportFilters = {
    billable: boolean | null;
    time_entry_type: string | null;
    tag_match_type: string | null;
    rounding_type: string | null;
    rounding_minutes: number | null;
    member_count: number;
    project_count: number;
    client_count: number;
    task_count: number;
    tag_count: number;
};

/** A UTC timestamp as a calendar day (YYYY-MM-DD) in the report's timezone. */
function dayInTimezone(timestamp: string, timezone: string | null | undefined): string {
    const dayjs = getDayJsInstance();
    const utc = dayjs.utc(timestamp);
    if (timezone) {
        try {
            return utc.tz(timezone).format('YYYY-MM-DD');
        } catch {
            // Unknown timezone: fall back to UTC below.
        }
    }
    return utc.format('YYYY-MM-DD');
}

/** "{start} – {end}", in the report's timezone and the organization's date format. */
export function sharedReportDateRange(
    start: string,
    end: string,
    timezone?: string | null,
    dateFormat?: DateFormat
): string {
    const startDay = formatDate(dayInTimezone(start, timezone), dateFormat);
    const endDay = formatDate(dayInTimezone(end, timezone), dateFormat);
    return startDay === endDay ? startDay : `${startDay} – ${endDay}`;
}

function countLabel(count: number, singular: string, plural: string): string {
    return `${count} ${count === 1 ? singular : plural}`;
}

/** Short labels for the saved filters; empty when the report has none. */
export function sharedReportFilterSummary(filters?: SharedReportFilters | null): string[] {
    if (!filters) {
        return [];
    }
    const parts: string[] = [];
    if (filters.member_count > 0) {
        parts.push(countLabel(filters.member_count, 'member', 'members'));
    }
    if (filters.client_count > 0) {
        parts.push(countLabel(filters.client_count, 'client', 'clients'));
    }
    if (filters.project_count > 0) {
        parts.push(countLabel(filters.project_count, 'project', 'projects'));
    }
    if (filters.task_count > 0) {
        parts.push(countLabel(filters.task_count, 'task', 'tasks'));
    }
    if (filters.tag_count > 0) {
        const tags = countLabel(filters.tag_count, 'tag', 'tags');
        parts.push(filters.tag_match_type === 'not_contains' ? `Without ${tags}` : tags);
    }
    if (filters.billable === true) {
        parts.push('Billable only');
    } else if (filters.billable === false) {
        parts.push('Non-billable only');
    }
    if (filters.time_entry_type === 'break') {
        parts.push('Breaks only');
    } else if (filters.time_entry_type === 'work') {
        parts.push('Work only');
    }
    if (filters.rounding_type && filters.rounding_minutes) {
        parts.push(`Rounded ${filters.rounding_type} to ${filters.rounding_minutes} min`);
    }
    return parts;
}
