import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed } from 'vue';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

const QUERY_KEY = 'appNotifications';

/**
 * Fork: the notification bell (timesheet submitted, approved, returned, reminders).
 * Polls every minute; one query is shared by every bell on the page.
 */
export function useAppNotifications() {
    const queryClient = useQueryClient();
    const organizationId = computed(() => getCurrentOrganizationId());
    const queryKey = computed(() => [QUERY_KEY, organizationId.value]);

    const query = useQuery({
        queryKey,
        queryFn: () => api.getMyNotifications({ params: { organization: organizationId.value! } }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value,
        staleTime: 1000 * 30,
        refetchInterval: 1000 * 60,
    });

    const markRead = useMutation({
        mutationFn: (ids?: string[]) =>
            api.markMyNotificationsRead(ids ? { ids } : {}, {
                params: { organization: organizationId.value! },
            }),
        onSettled: () => queryClient.invalidateQueries({ queryKey: [QUERY_KEY] }),
    });

    const notifications = computed(() => query.data.value?.notifications ?? []);
    const unreadCount = computed(() => query.data.value?.unread_count ?? 0);

    return { notifications, unreadCount, markRead, isLoading: query.isLoading };
}
