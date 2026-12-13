import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, type Ref } from 'vue';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canUseTimeSuggestions } from '@/utils/permissions';
import { useNotificationsStore } from '@/utils/notification';
import {
    type CalendarEventMatch,
    type GoogleCalendarEvent,
    type TimeSuggestionItem,
    type TimeSuggestionLists,
    withoutPinned,
} from '@/utils/timeSuggestions';

/**
 * A8: pinned, scheduled and recent suggestions of the current member for the week of `day` (any day, Y-m-d).
 */
export function useTimeSuggestionsQuery(day: Ref<string | undefined>) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const query = useQuery({
        queryKey: computed(() => ['timeSuggestions', organizationId.value, day.value ?? null]),
        queryFn: async () => {
            const response = await api.getTimeSuggestions({
                params: { organization: organizationId.value! },
                queries: day.value ? { week: day.value } : {},
            });
            return response.data as TimeSuggestionLists;
        },
        enabled: () => !!organizationId.value && canUseTimeSuggestions(),
        staleTime: 1000 * 60,
        placeholderData: (previous) => previous,
    });
    const lists = computed(() => (query.data.value ? withoutPinned(query.data.value) : undefined));
    return { ...query, lists };
}

export function useTimeSuggestionPins() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();
    // Pins without a task are shared with the project picker (pinned_projects), refresh both
    const invalidate = () =>
        Promise.all([
            queryClient.invalidateQueries({ queryKey: ['timeSuggestions'] }),
            queryClient.invalidateQueries({ queryKey: ['projectShortcuts'] }),
        ]);

    const pin = useMutation({
        mutationFn: (item: Pick<TimeSuggestionItem, 'project_id' | 'task_id'>) =>
            handleApiRequestNotifications(
                () =>
                    api.pinTimeSuggestion(
                        { project_id: item.project_id, task_id: item.task_id },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                undefined,
                'Could not pin the suggestion.'
            ),
        onSettled: invalidate,
    });
    const unpin = useMutation({
        mutationFn: (pinId: string) =>
            handleApiRequestNotifications(
                () =>
                    api.unpinTimeSuggestion(undefined, {
                        params: {
                            organization: getCurrentOrganizationId()!,
                            pinnedProject: pinId,
                        },
                    }),
                undefined,
                'Could not unpin the suggestion.'
            ),
        onSettled: invalidate,
    });

    return {
        pin: (item: Pick<TimeSuggestionItem, 'project_id' | 'task_id'>) => pin.mutateAsync(item),
        unpin: (pinId: string) => unpin.mutateAsync(pinId),
        busy: computed(() => pin.isPending.value || unpin.isPending.value),
    };
}

/**
 * A8: the project and task to preselect for each Google Calendar event (no AI, see HistoryCalendarEventMatcher).
 */
export function useCalendarEventMatches(events: Ref<GoogleCalendarEvent[]>) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const keys = computed(() =>
        events.value
            .map((event) => event.key)
            .sort()
            .join(',')
    );
    const query = useQuery({
        queryKey: computed(() => ['calendarEventMatches', organizationId.value, keys.value]),
        queryFn: async () => {
            const response = await api.matchCalendarEvents(
                {
                    // The signature carries the attendees as hashes; their emails never reach the browser
                    events: events.value.map((event) =>
                        event.match_signature
                            ? { key: event.key, signature: event.match_signature }
                            : { key: event.key, title: event.title }
                    ),
                },
                { params: { organization: organizationId.value! } }
            );
            return response.data as CalendarEventMatch[];
        },
        enabled: () => !!organizationId.value && canUseTimeSuggestions() && events.value.length > 0,
        staleTime: 1000 * 60 * 5,
    });
    const matches = computed(() => {
        const map = new Map<string, CalendarEventMatch>();
        for (const match of query.data.value ?? []) {
            if (match.project_id) map.set(match.key, match);
        }
        return map;
    });
    return { matches, isFetching: query.isFetching, refetch: query.refetch };
}
