import type { Report } from '@/packages/api/src';

/** A8: confirmation text for deleting a saved report; mentions the link only when it is public. */
export function reportDeleteMessage(report: Pick<Report, 'name' | 'is_public'>): string {
    const question = `Delete '${report.name}'?`;
    return report.is_public ? `${question} Its public link stops working immediately.` : question;
}

export const REPORT_DELETED = 'Report deleted';
export const REPORT_DELETE_FAILED = 'Could not delete the report';
