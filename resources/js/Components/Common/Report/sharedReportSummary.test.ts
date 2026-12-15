import { describe, expect, it } from 'vitest';
import { sharedReportDateRange, sharedReportFilterSummary } from './sharedReportSummary';

const NO_FILTERS = {
    billable: null,
    time_entry_type: null,
    tag_match_type: null,
    rounding_type: null,
    rounding_minutes: null,
    member_count: 0,
    project_count: 0,
    client_count: 0,
    task_count: 0,
    tag_count: 0,
};

describe('sharedReportDateRange', () => {
    it('shows the range as days in the report timezone', () => {
        // 1 Dec 00:00 to 31 Dec 23:59:59 in Vienna (UTC+1)
        expect(
            sharedReportDateRange(
                '2026-11-30T23:00:00Z',
                '2026-12-31T22:59:59Z',
                'Europe/Vienna',
                'hyphen-separated-yyyy-mm-dd'
            )
        ).toBe('2026-12-01 – 2026-12-31');
    });

    it('uses the organization date format', () => {
        expect(
            sharedReportDateRange(
                '2026-12-01T00:00:00Z',
                '2026-12-15T00:00:00Z',
                'UTC',
                'point-separated-d-m-yyyy'
            )
        ).toBe('1.12.2026 – 15.12.2026');
    });

    it('shows a single day once', () => {
        expect(
            sharedReportDateRange(
                '2026-12-15T00:00:00Z',
                '2026-12-15T23:59:59Z',
                'UTC',
                'hyphen-separated-yyyy-mm-dd'
            )
        ).toBe('2026-12-15');
    });

    it('falls back to UTC without a timezone', () => {
        expect(
            sharedReportDateRange(
                '2026-12-01T00:00:00Z',
                '2026-12-02T00:00:00Z',
                null,
                'hyphen-separated-yyyy-mm-dd'
            )
        ).toBe('2026-12-01 – 2026-12-02');
    });
});

describe('sharedReportFilterSummary', () => {
    it('is empty without filters', () => {
        expect(sharedReportFilterSummary(NO_FILTERS)).toEqual([]);
        expect(sharedReportFilterSummary(undefined)).toEqual([]);
    });

    it('summarises counts and flags', () => {
        expect(
            sharedReportFilterSummary({
                ...NO_FILTERS,
                member_count: 1,
                project_count: 3,
                tag_count: 2,
                tag_match_type: 'not_contains',
                billable: true,
                time_entry_type: 'break',
                rounding_type: 'up',
                rounding_minutes: 15,
            })
        ).toEqual([
            '1 member',
            '3 projects',
            'Without 2 tags',
            'Billable only',
            'Breaks only',
            'Rounded up to 15 min',
        ]);
    });
});
