/**
 * A8: the filters of Reporting → Overview and Detailed in the URL query string, so a filtered view can be bookmarked
 * or shared and carries over between the two tabs. Pure (de)serialisation here; `useReportingUrlFilters` connects it
 * to the refs of a page.
 *
 * Only values that differ from the defaults are written: ?members=a,b&projects=c&billable=true&start=2026-12-01
 */
import { watch, type Ref } from 'vue';
import type { TagMatchType } from '@/types/reporting';

export type RoundingType = 'up' | 'down' | 'nearest';

export type ReportingUrlFilters = {
    members: string[];
    projects: string[];
    tasks: string[];
    clients: string[];
    tags: string[];
    tagMatchType: TagMatchType;
    billable: 'true' | 'false' | null;
    entryType: 'work' | 'break' | null;
    rounding: { type: RoundingType; minutes: number } | null;
    /** First day (YYYY-MM-DD), null when not in the URL */
    start: string | null;
    /** Last day (YYYY-MM-DD), null when not in the URL */
    end: string | null;
    /** Overview only: group and sub-group of the table */
    group: string | null;
    subGroup: string | null;
};

export const DEFAULT_REPORTING_FILTERS: ReportingUrlFilters = {
    members: [],
    projects: [],
    tasks: [],
    clients: [],
    tags: [],
    tagMatchType: 'contains',
    billable: null,
    entryType: 'work',
    rounding: null,
    start: null,
    end: null,
    group: null,
    subGroup: null,
};

/** The query keys this module owns; other keys in the URL are kept as they are. */
export const REPORTING_FILTER_KEYS = [
    'members',
    'projects',
    'tasks',
    'clients',
    'tags',
    'tag_match',
    'billable',
    'type',
    'rounding',
    'start',
    'end',
    'group',
    'sub_group',
] as const;

const ID_PATTERN = /^[A-Za-z0-9-]{1,64}$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const GROUP_PATTERN = /^[a-z_]{1,32}$/;

function parseIds(value: string | null): string[] {
    if (!value) return [];
    return [
        ...new Set(
            value
                .split(',')
                .map((id) => id.trim())
                .filter((id) => ID_PATTERN.test(id))
        ),
    ];
}

/** Reads the filters from a query string ("?a=b" or "a=b"). Invalid values fall back to the defaults. */
export function parseReportingFilters(search: string): ReportingUrlFilters {
    const params = new URLSearchParams(search.startsWith('?') ? search.slice(1) : search);
    const billable = params.get('billable');
    const type = params.get('type');
    const tagMatch = params.get('tag_match');
    const roundingMatch = /^(up|down|nearest)-(\d{1,3})$/.exec(params.get('rounding') ?? '');
    const roundingMinutes = roundingMatch ? Number(roundingMatch[2]) : 0;
    const start = params.get('start');
    const end = params.get('end');
    const group = params.get('group');
    const subGroup = params.get('sub_group');

    return {
        members: parseIds(params.get('members')),
        projects: parseIds(params.get('projects')),
        tasks: parseIds(params.get('tasks')),
        clients: parseIds(params.get('clients')),
        tags: parseIds(params.get('tags')),
        tagMatchType: tagMatch === 'not_contains' ? 'not_contains' : 'contains',
        billable: billable === 'true' || billable === 'false' ? billable : null,
        entryType: type === 'break' ? 'break' : type === 'all' ? null : 'work',
        rounding:
            roundingMatch && roundingMinutes > 0
                ? { type: roundingMatch[1] as RoundingType, minutes: roundingMinutes }
                : null,
        start: start && DATE_PATTERN.test(start) ? start : null,
        end: end && DATE_PATTERN.test(end) ? end : null,
        group: group && GROUP_PATTERN.test(group) ? group : null,
        subGroup: subGroup && GROUP_PATTERN.test(subGroup) ? subGroup : null,
    };
}

/**
 * Writes the filters into a query string without the leading "?". Keys of other features in `base` are kept;
 * this module's keys are replaced. Defaults are left out, so an unfiltered view has a clean URL.
 */
export function serializeReportingFilters(filters: ReportingUrlFilters, base = ''): string {
    const params = new URLSearchParams(base.startsWith('?') ? base.slice(1) : base);
    for (const key of REPORTING_FILTER_KEYS) {
        params.delete(key);
    }
    const ids: [string, string[]][] = [
        ['members', filters.members],
        ['projects', filters.projects],
        ['tasks', filters.tasks],
        ['clients', filters.clients],
        ['tags', filters.tags],
    ];
    for (const [key, values] of ids) {
        if (values.length > 0) params.set(key, values.join(','));
    }
    if (filters.tags.length > 0 && filters.tagMatchType !== 'contains') {
        params.set('tag_match', filters.tagMatchType);
    }
    if (filters.billable !== null) params.set('billable', filters.billable);
    if (filters.entryType !== 'work') params.set('type', filters.entryType ?? 'all');
    if (filters.rounding) {
        params.set('rounding', `${filters.rounding.type}-${filters.rounding.minutes}`);
    }
    if (filters.start) params.set('start', filters.start);
    if (filters.end) params.set('end', filters.end);
    if (filters.group) params.set('group', filters.group);
    if (filters.subGroup) params.set('sub_group', filters.subGroup);
    // Commas in ID lists stay readable
    return params.toString().replace(/%2C/g, ',');
}

/** Whether any filter (not the dates or grouping) differs from the defaults: "Clear filters" is offered then. */
export function hasActiveFilters(filters: ReportingUrlFilters): boolean {
    return (
        filters.members.length > 0 ||
        filters.projects.length > 0 ||
        filters.tasks.length > 0 ||
        filters.clients.length > 0 ||
        filters.tags.length > 0 ||
        filters.billable !== null ||
        filters.entryType !== 'work' ||
        filters.rounding !== null
    );
}

/** The query string of the filters for a link to another reporting tab ("?..." or ""). */
export function reportingFilterQuery(search: string, includeGrouping: boolean): string {
    const filters = parseReportingFilters(search);
    const query = serializeReportingFilters(
        includeGrouping ? filters : { ...filters, group: null, subGroup: null }
    );
    return query === '' ? '' : `?${query}`;
}

export type ReportingFilterRefs = {
    members: Ref<string[]>;
    projects: Ref<string[]>;
    tasks: Ref<string[]>;
    clients: Ref<string[]>;
    tags: Ref<string[]>;
    tagMatchType: Ref<TagMatchType>;
    billable: Ref<'true' | 'false' | null>;
    entryType: Ref<'work' | 'break' | null>;
    roundingEnabled: Ref<boolean>;
    roundingType: Ref<RoundingType>;
    roundingMinutes: Ref<number>;
    startDate: Ref<string>;
    endDate: Ref<string>;
    group?: Ref<string>;
    subGroup?: Ref<string>;
};

export type ReportingDateAdapter = {
    /** The stored date value (ISO timestamp) as YYYY-MM-DD in the user's timezone */
    toDay: (value: string) => string;
    /** A YYYY-MM-DD day as the stored date value */
    fromDay: (day: string) => string;
};

/** The current filters of the refs. */
export function filtersFromRefs(
    refs: ReportingFilterRefs,
    dates: ReportingDateAdapter
): ReportingUrlFilters {
    return {
        members: [...refs.members.value],
        projects: [...refs.projects.value],
        tasks: [...refs.tasks.value],
        clients: [...refs.clients.value],
        tags: [...refs.tags.value],
        tagMatchType: refs.tagMatchType.value,
        billable: refs.billable.value,
        entryType: refs.entryType.value,
        rounding: refs.roundingEnabled.value
            ? { type: refs.roundingType.value, minutes: refs.roundingMinutes.value }
            : null,
        start: refs.startDate.value ? dates.toDay(refs.startDate.value) : null,
        end: refs.endDate.value ? dates.toDay(refs.endDate.value) : null,
        group: refs.group?.value ?? null,
        subGroup: refs.subGroup?.value ?? null,
    };
}

/** Sets the refs to the filters; dates and grouping only when they are given. */
export function applyFiltersToRefs(
    filters: ReportingUrlFilters,
    refs: ReportingFilterRefs,
    dates: ReportingDateAdapter
): void {
    refs.members.value = filters.members;
    refs.projects.value = filters.projects;
    refs.tasks.value = filters.tasks;
    refs.clients.value = filters.clients;
    refs.tags.value = filters.tags;
    refs.tagMatchType.value = filters.tagMatchType;
    refs.billable.value = filters.billable;
    refs.entryType.value = filters.entryType;
    refs.roundingEnabled.value = filters.rounding !== null;
    if (filters.rounding) {
        refs.roundingType.value = filters.rounding.type;
        refs.roundingMinutes.value = filters.rounding.minutes;
    }
    if (filters.start) refs.startDate.value = dates.fromDay(filters.start);
    if (filters.end) refs.endDate.value = dates.fromDay(filters.end);
    if (filters.group && refs.group) refs.group.value = filters.group;
    if (filters.subGroup && refs.subGroup) refs.subGroup.value = filters.subGroup;
}

/**
 * Reads the filters from the URL once, then keeps the URL in sync (history.replaceState, no reload).
 */
export function useReportingUrlFilters(
    refs: ReportingFilterRefs,
    dates: ReportingDateAdapter
): void {
    if (typeof window !== 'undefined') {
        applyFiltersToRefs(parseReportingFilters(window.location.search), refs, dates);
    }

    watch(
        () => filtersFromRefs(refs, dates),
        (filters) => {
            if (typeof window === 'undefined') return;
            const query = serializeReportingFilters(filters, window.location.search);
            const url = `${window.location.pathname}${query ? `?${query}` : ''}${window.location.hash}`;
            if (
                url !==
                `${window.location.pathname}${window.location.search}${window.location.hash}`
            ) {
                // Keep Inertia's page state in history.state
                window.history.replaceState(window.history.state, '', url);
            }
        },
        { deep: true, immediate: true }
    );
}
