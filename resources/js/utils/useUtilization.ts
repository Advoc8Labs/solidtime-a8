import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type {
    MemberUtilization,
    UtilizationReport,
    UtilizationReportQuery,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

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
            'utilization-report',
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
            'utilization-member',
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
