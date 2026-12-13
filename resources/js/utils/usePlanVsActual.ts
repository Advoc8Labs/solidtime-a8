import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type { PlanVsActualQuery, PlanVsActualReport } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

/**
 * A8: planned vs tracked time and money per project and client (GET /resourcing/plan-vs-actual).
 */
export function usePlanVsActualQuery(
    queryParams: MaybeRefOrGetter<PlanVsActualQuery>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => [
            'plan-vs-actual',
            getCurrentOrganizationId(),
            toValue(queryParams),
        ]),
        queryFn: () =>
            api.getPlanVsActualReport({
                params: { organization: getCurrentOrganizationId() ?? '' },
                queries: toValue(queryParams),
            }),
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 30,
    });

    const report = computed<PlanVsActualReport | null>(() => query.data.value?.data ?? null);

    return { ...query, report };
}
