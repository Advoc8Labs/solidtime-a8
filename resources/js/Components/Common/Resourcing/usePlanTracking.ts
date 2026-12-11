import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref, toValue, type MaybeRefOrGetter } from 'vue';
import { api } from '@/packages/api/src';
import type { PlanTrackingCompare, ProjectPlanTracking } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { FIX_SUCCESS_MESSAGES, type PlanFixCall } from './planTracking';
import { projectPlanKeyPrefix } from './useProjectPlan';

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

export function planTrackingKeyPrefix(projectId: string) {
    return ['project-plan-tracking', getCurrentOrganizationId(), projectId] as const;
}

/** The Tracking tab data of a project, compared with the latest version, the baseline or the live plan. */
export function usePlanTrackingQuery(
    projectId: MaybeRefOrGetter<string>,
    compare: MaybeRefOrGetter<PlanTrackingCompare>
) {
    const query = useQuery({
        queryKey: computed(() => [...planTrackingKeyPrefix(toValue(projectId)), toValue(compare)]),
        queryFn: async () => {
            const response = await api.getProjectPlanTracking({
                params: { organization: requireOrganizationId(), project: toValue(projectId) },
                queries: { compare: toValue(compare) },
            });
            return response.data;
        },
        enabled: () => !!getCurrentOrganizationId(),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 15,
    });

    const tracking = computed<ProjectPlanTracking | null>(() => query.data.value ?? null);

    return { ...query, tracking };
}

/**
 * Applies the API fixes of the attention list (cells, stretch, add to plan) with a pending state per item,
 * a success toast, and a refetch of tracking and of the plan afterwards: every fix makes the other
 * suggestions stale, because they are computed together on the server.
 */
export function usePlanTrackingFixes(projectId: MaybeRefOrGetter<string>) {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();
    const pending = ref<Set<string>>(new Set());

    function setPending(key: string, value: boolean) {
        const next = new Set(pending.value);
        if (value) next.add(key);
        else next.delete(key);
        pending.value = next;
    }

    async function refresh() {
        const project = toValue(projectId);
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: planTrackingKeyPrefix(project) }),
            queryClient.invalidateQueries({ queryKey: projectPlanKeyPrefix(project) }),
            queryClient.invalidateQueries({ queryKey: ['resourcing-team'] }),
        ]);
    }

    function request(call: PlanFixCall, organization: string): (() => Promise<unknown>) | null {
        switch (call.kind) {
            case 'upsert_cells':
                return () =>
                    api.upsertPlanCells(call.body, {
                        params: { organization, project: call.projectId },
                    });
            case 'stretch':
                return () =>
                    api.stretchAllocation(call.body, {
                        params: { organization, allocation: call.allocationId },
                    });
            case 'create_allocation':
                return () =>
                    api.createAllocation(call.body, {
                        params: { organization, project: call.projectId },
                    });
            default:
                return null;
        }
    }

    /** Runs an API fix. Links (find someone) and "open in plan" are handled by the component. */
    async function apply(key: string, call: PlanFixCall): Promise<boolean> {
        const run = request(call, requireOrganizationId());
        if (!run || pending.value.has(key)) return false;
        setPending(key, true);
        try {
            await handleApiRequestNotifications(
                run,
                FIX_SUCCESS_MESSAGES[call.kind as keyof typeof FIX_SUCCESS_MESSAGES],
                'Failed to apply the fix'
            );
            if (call.kind === 'create_allocation') {
                queryClient.invalidateQueries({ queryKey: ['projectMembers'] });
            }
            await refresh();
            return true;
        } catch {
            // The error is shown as a notification; refresh anyway, the suggestion may be stale.
            await refresh();
            return false;
        } finally {
            setPending(key, false);
        }
    }

    return { pending, apply, refresh };
}
