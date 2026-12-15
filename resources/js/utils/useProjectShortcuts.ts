import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, provide } from 'vue';
import { api, type MyResourcing, type ProjectShortcuts } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canUseProjectShortcuts } from '@/utils/permissions';
import { useMyResourcingQuery } from '@/utils/useMyResourcing';
import { plannedProjectHints } from '@/Components/Dashboard/myPlan';
import { useNotificationsStore } from '@/utils/notification';
import {
    projectShortcutsKey,
    type ProjectShortcutGroup,
} from '@/packages/ui/src/Project/projectShortcuts';

const QUERY_KEY = 'projectShortcuts';

/**
 * The groups at the top of every project picker, in this order:
 * - Scheduled this week: the member's resourcing plan lines, with the hours left
 * - Pinned: the projects the member pinned, in the order they were pinned
 * - Recent: projects tracked in the last 30 days that are in neither group above
 *
 * A project can be both scheduled and pinned, it then shows in both groups.
 */
export function buildProjectShortcutGroups(
    plan: MyResourcing | null | undefined,
    shortcuts: ProjectShortcuts | null | undefined
): ProjectShortcutGroup[] {
    const scheduled = plannedProjectHints(plan);
    const pinned = shortcuts?.pinned_project_ids ?? [];
    const shown = new Set([...scheduled.map((item) => item.projectId), ...pinned]);
    const recent = (shortcuts?.recent_project_ids ?? []).filter((id) => !shown.has(id));

    const groups: ProjectShortcutGroup[] = [];
    if (scheduled.length > 0) {
        groups.push({ id: 'scheduled', name: 'Scheduled this week', items: scheduled });
    }
    if (pinned.length > 0) {
        groups.push({
            id: 'pinned',
            name: 'Pinned',
            items: pinned.map((projectId) => ({ projectId })),
        });
    }
    if (recent.length > 0) {
        groups.push({
            id: 'recent',
            // A8: one name for recent items everywhere
            name: 'Recent',
            items: recent.map((projectId) => ({ projectId })),
        });
    }
    return groups;
}

export function useProjectShortcutsQuery() {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => [QUERY_KEY, organizationId.value]),
        queryFn: () =>
            api.getProjectShortcuts({
                params: { organization: organizationId.value! },
            }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value && canUseProjectShortcuts(),
        staleTime: 1000 * 60,
    });
}

/**
 * Provides the shortcut groups and pinning to every project picker below the calling component.
 * Called once, in the app layout.
 */
export function provideProjectShortcuts() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();
    const organizationId = computed(() => getCurrentOrganizationId());
    const queryKey = computed(() => [QUERY_KEY, organizationId.value]);

    const { data: plan } = useMyResourcingQuery();
    const { data: shortcuts } = useProjectShortcutsQuery();

    const pinnedProjectIds = computed(() => shortcuts.value?.pinned_project_ids ?? []);
    const groups = computed(() => buildProjectShortcutGroups(plan.value, shortcuts.value));

    type Cached = { data: ProjectShortcuts };

    const { mutate } = useMutation({
        mutationFn: async ({ projectId, pin }: { projectId: string; pin: boolean }) => {
            const organization = organizationId.value;
            if (!organization) {
                return;
            }
            await handleApiRequestNotifications(
                async () => {
                    if (pin) {
                        await api.pinProject(
                            { project_id: projectId },
                            { params: { organization } }
                        );
                    } else {
                        await api.unpinProject(undefined, {
                            params: { organization, project: projectId },
                        });
                    }
                },
                undefined,
                pin ? 'Failed to pin the project' : 'Failed to unpin the project'
            );
        },
        // Optimistic: the pin shows at once, the server answer replaces it
        onMutate: async ({ projectId, pin }) => {
            await queryClient.cancelQueries({ queryKey: queryKey.value });
            const previous = queryClient.getQueryData<Cached>(queryKey.value);
            if (previous) {
                const ids = previous.data.pinned_project_ids.filter((id) => id !== projectId);
                queryClient.setQueryData<Cached>(queryKey.value, {
                    ...previous,
                    data: {
                        ...previous.data,
                        pinned_project_ids: pin ? [...ids, projectId] : ids,
                    },
                });
            }
            return { previous };
        },
        onError: (_error, _variables, context) => {
            if (context?.previous) {
                queryClient.setQueryData(queryKey.value, context.previous);
            }
        },
        onSettled: () =>
            Promise.all([
                queryClient.invalidateQueries({ queryKey: [QUERY_KEY] }),
                // A8: project pins also show in the time suggestions panel
                queryClient.invalidateQueries({ queryKey: ['timeSuggestions'] }),
            ]),
    });

    function togglePin(projectId: string) {
        if (!canUseProjectShortcuts()) {
            return;
        }
        mutate({ projectId, pin: !pinnedProjectIds.value.includes(projectId) });
    }

    provide(projectShortcutsKey, { groups, pinnedProjectIds, togglePin });
}
