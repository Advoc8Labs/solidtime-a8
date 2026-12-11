import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type {
    CreateHolidayBody,
    CreateMemberLeaveBody,
    Holiday,
    MemberLeave,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

/**
 * Leaves of one member (the member themself or someone with members:update), latest first.
 */
export function useMemberLeavesQuery(
    memberId: MaybeRefOrGetter<string | null>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => ['member-leaves', getCurrentOrganizationId(), toValue(memberId)]),
        queryFn: async () => {
            const member = toValue(memberId);
            if (!member) throw new Error('No member');
            return api.getMemberLeaves({
                params: { organization: requireOrganizationId(), member },
            });
        },
        enabled: () => !!getCurrentOrganizationId() && !!toValue(memberId) && toValue(enabled),
        staleTime: 1000 * 30,
    });

    const leaves = computed<MemberLeave[]>(() => query.data.value?.data ?? []);

    return { ...query, leaves };
}

export function useMemberLeaveMutations(memberId: MaybeRefOrGetter<string>) {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: ['member-leaves'] });
    }

    const createLeave = useMutation({
        mutationFn: (body: CreateMemberLeaveBody) =>
            handleApiRequestNotifications(
                () =>
                    api.createMemberLeave(body, {
                        params: {
                            organization: requireOrganizationId(),
                            member: toValue(memberId),
                        },
                    }),
                'Leave added',
                'Failed to add leave'
            ),
        onSuccess: invalidate,
    });

    const deleteLeave = useMutation({
        mutationFn: (leaveId: string) =>
            handleApiRequestNotifications(
                () =>
                    api.deleteMemberLeave(undefined, {
                        params: { organization: requireOrganizationId(), leave: leaveId },
                    }),
                'Leave removed',
                'Failed to remove leave'
            ),
        onSuccess: invalidate,
    });

    return { createLeave, deleteLeave };
}

/**
 * Public holidays of the current organization, ordered by date. Every member can see them.
 */
export function useHolidaysQuery() {
    const query = useQuery({
        queryKey: computed(() => ['holidays', getCurrentOrganizationId()]),
        queryFn: () =>
            api.getHolidays({
                params: { organization: requireOrganizationId() },
            }),
        enabled: () => !!getCurrentOrganizationId(),
        staleTime: 1000 * 60,
    });

    const holidays = computed<Holiday[]>(() => query.data.value?.data ?? []);

    return { ...query, holidays };
}

export function useHolidayMutations() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: ['holidays'] });
    }

    const createHoliday = useMutation({
        mutationFn: (body: CreateHolidayBody) =>
            handleApiRequestNotifications(
                () =>
                    api.createHoliday(body, {
                        params: { organization: requireOrganizationId() },
                    }),
                'Holiday added',
                'Failed to add holiday'
            ),
        onSuccess: invalidate,
    });

    const deleteHoliday = useMutation({
        mutationFn: (holidayId: string) =>
            handleApiRequestNotifications(
                () =>
                    api.deleteHoliday(undefined, {
                        params: { organization: requireOrganizationId(), holiday: holidayId },
                    }),
                'Holiday removed',
                'Failed to remove holiday'
            ),
        onSuccess: invalidate,
    });

    return { createHoliday, deleteHoliday };
}
