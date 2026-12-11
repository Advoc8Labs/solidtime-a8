import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type {
    CreateUtilizationTargetDefaultBody,
    UpdateUtilizationTargetDefaultBody,
    UtilizationTargetDefault,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationStore } from '@/utils/useOrganization';

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

/**
 * Utilization target defaults of the current organization (by job title, department and employment type).
 * Every member can read them.
 */
export function useUtilizationTargetDefaultsQuery(enabled: MaybeRefOrGetter<boolean> = true) {
    const query = useQuery({
        queryKey: computed(() => ['utilization-target-defaults', getCurrentOrganizationId()]),
        queryFn: () =>
            api.getUtilizationTargetDefaults({
                params: { organization: requireOrganizationId() },
            }),
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        staleTime: 1000 * 60,
    });

    const targetDefaults = computed<UtilizationTargetDefault[]>(() => query.data.value?.data ?? []);

    return { ...query, targetDefaults };
}

export function useUtilizationTargetDefaultMutations() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: ['utilization-target-defaults'] });
        // Targets that members inherit changed
        queryClient.invalidateQueries({ queryKey: ['utilization'] });
    }

    const createTargetDefault = useMutation({
        mutationFn: (body: CreateUtilizationTargetDefaultBody) =>
            handleApiRequestNotifications(
                () =>
                    api.createUtilizationTargetDefault(body, {
                        params: { organization: requireOrganizationId() },
                    }),
                'Target added',
                'Failed to add target'
            ),
        onSuccess: invalidate,
    });

    const updateTargetDefault = useMutation({
        mutationFn: ({ id, body }: { id: string; body: UpdateUtilizationTargetDefaultBody }) =>
            handleApiRequestNotifications(
                () =>
                    api.updateUtilizationTargetDefault(body, {
                        params: {
                            organization: requireOrganizationId(),
                            utilizationTargetDefault: id,
                        },
                    }),
                'Target updated',
                'Failed to update target'
            ),
        onSuccess: invalidate,
    });

    const deleteTargetDefault = useMutation({
        mutationFn: (id: string) =>
            handleApiRequestNotifications(
                () =>
                    api.deleteUtilizationTargetDefault(undefined, {
                        params: {
                            organization: requireOrganizationId(),
                            utilizationTargetDefault: id,
                        },
                    }),
                'Target removed',
                'Failed to remove target'
            ),
        onSuccess: invalidate,
    });

    return { createTargetDefault, updateTargetDefault, deleteTargetDefault };
}

/**
 * Turns the weekly utilization email on or off (organizations.utilization_digest_enabled).
 */
export function useUtilizationDigestMutation() {
    const queryClient = useQueryClient();
    const organizationStore = useOrganizationStore();

    return useMutation({
        // The store shows the success and error notifications and refetches the organization
        mutationFn: (enabled: boolean) =>
            organizationStore.updateOrganization({ utilization_digest_enabled: enabled }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['organization'] });
        },
    });
}
