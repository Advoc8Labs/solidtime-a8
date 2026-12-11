import { useQuery } from '@tanstack/vue-query';
import { computed } from 'vue';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canViewOwnResourcing } from '@/utils/permissions';

/**
 * The current member's plan for this week and the next 4 weeks (dashboard card, timer project picker).
 * Disabled without the resourcing:view:own permission; data is then undefined.
 */
export function useMyResourcingQuery() {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => ['myResourcing', organizationId.value]),
        queryFn: () =>
            api.getMyResourcing({
                params: { organization: organizationId.value! },
            }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value && canViewOwnResourcing(),
        staleTime: 1000 * 60 * 5,
    });
}
