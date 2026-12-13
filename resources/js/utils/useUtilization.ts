import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type {
    MemberUtilization,
    UtilizationReport,
    UtilizationReportQuery,
    UtilizationSummary,
    UtilizationSummaryMemberResponse,
    UtilizationSummaryQuery,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

// All utilization query keys start with 'utilization', so settings changes can invalidate them
// with the ['utilization'] prefix.

export type UtilizationMonthParams = {
    /** Month (YYYY-MM) */
    month: string;
    /** Only this member (employees must pass their own member ID) */
    memberId?: string;
    includePlaceholders: boolean;
};

/**
 * The utilization report for a single month (dashboard cards, Team view flags).
 * Pass null to disable the query, e.g. without the needed permission.
 */
export function useUtilizationMonthQuery(params: MaybeRefOrGetter<UtilizationMonthParams | null>) {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => ['utilization', 'month', organizationId.value, toValue(params)]),
        queryFn: () => {
            const value = toValue(params)!;
            return api.getUtilizationReport({
                params: { organization: organizationId.value! },
                queries: {
                    from: value.month,
                    to: value.month,
                    member_id: value.memberId,
                    include_placeholders: value.includePlaceholders ? 'true' : 'false',
                },
            });
        },
        select: (response) => response.data,
        enabled: () => !!organizationId.value && toValue(params) !== null,
        staleTime: 1000 * 60 * 5,
    });
}

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

/**
 * People × months of the utilization report (GET /utilization).
 */
export function useUtilizationReportQuery(
    queryParams: MaybeRefOrGetter<UtilizationReportQuery>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => [
            'utilization',
            'report',
            getCurrentOrganizationId(),
            toValue(queryParams),
        ]),
        queryFn: () =>
            api.getUtilizationReport({
                params: { organization: requireOrganizationId() },
                queries: toValue(queryParams),
            }),
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 30,
    });

    const report = computed<UtilizationReport | null>(() => query.data.value?.data ?? null);

    return { ...query, report };
}

/**
 * One person's month with the per-project breakdown (GET /utilization/members/{member}?month=).
 * Disabled while `memberId` or `month` is null.
 */
export function useMemberUtilizationQuery(
    memberId: MaybeRefOrGetter<string | null>,
    month: MaybeRefOrGetter<string | null>
) {
    const query = useQuery({
        queryKey: computed(() => [
            'utilization',
            'member',
            getCurrentOrganizationId(),
            toValue(memberId),
            toValue(month),
        ]),
        queryFn: () =>
            api.getMemberUtilization({
                params: {
                    organization: requireOrganizationId(),
                    member: toValue(memberId) ?? '',
                },
                queries: { month: toValue(month) },
            }),
        enabled: () =>
            !!getCurrentOrganizationId() && toValue(memberId) !== null && toValue(month) !== null,
        staleTime: 1000 * 30,
    });

    const detail = computed<MemberUtilization | null>(() => query.data.value?.data ?? null);

    return { ...query, detail };
}

/**
 * A8: department utilization for one month or quarter (GET /utilization/summary).
 */
export function useUtilizationSummaryQuery(
    queryParams: MaybeRefOrGetter<UtilizationSummaryQuery>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => [
            'utilization',
            'summary',
            getCurrentOrganizationId(),
            toValue(queryParams),
        ]),
        queryFn: () =>
            api.getUtilizationSummary({
                params: { organization: requireOrganizationId() },
                queries: toValue(queryParams),
            }),
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 30,
    });

    const summary = computed<UtilizationSummary | null>(() => query.data.value?.data ?? null);

    return { ...query, summary };
}

/**
 * A8: one person's hours by project for a month or quarter (GET /utilization/summary/members/{member}).
 * Disabled while `memberId` or `period` is null.
 */
export function useUtilizationSummaryMemberQuery(
    memberId: MaybeRefOrGetter<string | null>,
    period: MaybeRefOrGetter<string | null>
) {
    const query = useQuery({
        queryKey: computed(() => [
            'utilization',
            'summary-member',
            getCurrentOrganizationId(),
            toValue(memberId),
            toValue(period),
        ]),
        queryFn: () =>
            api.getUtilizationSummaryMember({
                params: {
                    organization: requireOrganizationId(),
                    member: toValue(memberId) ?? '',
                },
                queries: { period: toValue(period) ?? undefined },
            }),
        enabled: () =>
            !!getCurrentOrganizationId() && toValue(memberId) !== null && toValue(period) !== null,
        staleTime: 1000 * 30,
    });

    const projects = computed<UtilizationSummaryMemberResponse['data']['projects']>(
        () => query.data.value?.data.projects ?? []
    );

    return { ...query, projects };
}
