import { useQuery } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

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
        queryKey: computed(() => ['utilizationMonth', organizationId.value, toValue(params)]),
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
