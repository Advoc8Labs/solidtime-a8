import { describe, expect, it } from 'vitest';
import { ref } from 'vue';
import type { TagMatchType } from '@/types/reporting';
import {
    DEFAULT_REPORTING_FILTERS,
    applyFiltersToRefs,
    filtersFromRefs,
    hasActiveFilters,
    parseReportingFilters,
    reportingFilterQuery,
    serializeReportingFilters,
    type RoundingType,
} from './reportingUrlFilters';

const MEMBER = '9a1b2c3d-0000-4000-8000-000000000001';
const PROJECT = '9a1b2c3d-0000-4000-8000-000000000002';

describe('reporting filters in the URL', () => {
    it('writes nothing for the defaults', () => {
        expect(serializeReportingFilters(DEFAULT_REPORTING_FILTERS)).toBe('');
        expect(parseReportingFilters('')).toEqual(DEFAULT_REPORTING_FILTERS);
    });

    it('round-trips every filter', () => {
        const filters = {
            ...DEFAULT_REPORTING_FILTERS,
            members: [MEMBER],
            projects: [PROJECT, 'p2'],
            tasks: ['t1'],
            clients: ['c1'],
            tags: ['g1', 'g2'],
            tagMatchType: 'not_contains' as const,
            billable: 'false' as const,
            entryType: null,
            rounding: { type: 'up' as const, minutes: 15 },
            start: '2026-12-01',
            end: '2026-12-15',
            group: 'project',
            subGroup: 'task',
        };
        const query = serializeReportingFilters(filters);
        expect(query).toContain(`members=${MEMBER}`);
        expect(query).toContain(`projects=${PROJECT},p2`);
        expect(query).toContain('type=all');
        expect(query).toContain('rounding=up-15');
        expect(parseReportingFilters(`?${query}`)).toEqual(filters);
    });

    it('keeps keys of other features and replaces its own', () => {
        const query = serializeReportingFilters(
            { ...DEFAULT_REPORTING_FILTERS, billable: 'true' },
            '?page=2&billable=false&members=old'
        );
        expect(query).toBe('page=2&billable=true');
    });

    it('drops invalid values', () => {
        const filters = parseReportingFilters(
            '?members=ok,<script>,ok&billable=maybe&type=other&rounding=sideways-5&start=12/01/2026&group=Project!&tag_match=x'
        );
        expect(filters.members).toEqual(['ok']);
        expect(filters.billable).toBeNull();
        expect(filters.entryType).toBe('work');
        expect(filters.rounding).toBeNull();
        expect(filters.start).toBeNull();
        expect(filters.group).toBeNull();
        expect(filters.tagMatchType).toBe('contains');
        expect(parseReportingFilters('?type=break').entryType).toBe('break');
        expect(parseReportingFilters('?rounding=nearest-0').rounding).toBeNull();
    });

    it('only writes the tag match with tags', () => {
        expect(
            serializeReportingFilters({
                ...DEFAULT_REPORTING_FILTERS,
                tagMatchType: 'not_contains',
            })
        ).toBe('');
    });

    it('knows when filters are active, ignoring dates and grouping', () => {
        expect(hasActiveFilters(DEFAULT_REPORTING_FILTERS)).toBe(false);
        expect(
            hasActiveFilters({ ...DEFAULT_REPORTING_FILTERS, start: '2026-12-01', group: 'task' })
        ).toBe(false);
        expect(hasActiveFilters({ ...DEFAULT_REPORTING_FILTERS, tags: ['a'] })).toBe(true);
        expect(hasActiveFilters({ ...DEFAULT_REPORTING_FILTERS, billable: 'true' })).toBe(true);
        expect(hasActiveFilters({ ...DEFAULT_REPORTING_FILTERS, entryType: null })).toBe(true);
    });

    it('builds the query for a link to the other tab', () => {
        expect(reportingFilterQuery('?members=a&group=task&page=3', false)).toBe('?members=a');
        expect(reportingFilterQuery('?members=a&group=task', true)).toBe('?members=a&group=task');
        expect(reportingFilterQuery('', true)).toBe('');
    });

    it('reads and sets the refs of a page', () => {
        const refs = {
            members: ref<string[]>([]),
            projects: ref<string[]>([]),
            tasks: ref<string[]>([]),
            clients: ref<string[]>([]),
            tags: ref<string[]>([]),
            tagMatchType: ref<TagMatchType>('contains'),
            billable: ref<'true' | 'false' | null>(null),
            entryType: ref<'work' | 'break' | null>('work'),
            roundingEnabled: ref(false),
            roundingType: ref<RoundingType>('nearest'),
            roundingMinutes: ref(15),
            startDate: ref('2026-12-01T00:00:00+01:00'),
            endDate: ref('2026-12-14T00:00:00+01:00'),
        };
        const dates = {
            toDay: (value: string) => value.slice(0, 10),
            fromDay: (day: string) => `${day}T00:00:00+01:00`,
        };
        applyFiltersToRefs(
            parseReportingFilters('?members=a,b&billable=true&rounding=down-30&start=2026-11-01'),
            refs,
            dates
        );
        expect(refs.members.value).toEqual(['a', 'b']);
        expect(refs.billable.value).toBe('true');
        expect(refs.roundingEnabled.value).toBe(true);
        expect(refs.roundingType.value).toBe('down');
        expect(refs.roundingMinutes.value).toBe(30);
        expect(refs.startDate.value).toBe('2026-11-01T00:00:00+01:00');
        // The end date was not in the URL and stays
        expect(refs.endDate.value).toBe('2026-12-14T00:00:00+01:00');
        expect(serializeReportingFilters(filtersFromRefs(refs, dates))).toBe(
            'members=a,b&billable=true&rounding=down-30&start=2026-11-01&end=2026-12-14'
        );
    });
});
