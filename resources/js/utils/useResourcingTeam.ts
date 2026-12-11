import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import type { ResourcingTeamQuery, TeamPerson, TeamUnassignedRole } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { isApiValidationError } from '@/utils/apiValidation';
import { bookingCells, bookingPlan } from '@/Components/Common/Resourcing/teamView';

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

/**
 * People × weeks of the Team view (GET /resourcing/team), most free first.
 */
export function useResourcingTeamQuery(queryParams: MaybeRefOrGetter<ResourcingTeamQuery>) {
    const query = useQuery({
        queryKey: computed(() => [
            'resourcing-team',
            getCurrentOrganizationId(),
            toValue(queryParams),
        ]),
        queryFn: () =>
            api.getResourcingTeam({
                params: { organization: requireOrganizationId() },
                queries: toValue(queryParams),
            }),
        enabled: () => !!getCurrentOrganizationId(),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 30,
    });

    const people = computed<TeamPerson[]>(() => query.data.value?.data ?? []);
    const weeks = computed<string[]>(() => query.data.value?.weeks ?? []);
    const unassignedRoles = computed<TeamUnassignedRole[]>(
        () => query.data.value?.unassigned_roles ?? []
    );

    return { ...query, people, weeks, unassignedRoles };
}

export type BookingInput = {
    projectId: string;
    memberId: string;
    monday: string;
    hoursPerWeek: number;
    weeks: number;
};

/**
 * Books a person onto a project: a new plan line with the hours spread over the weeks. If the person already has a
 * line on the project (422 on member_id), the hours are added to that line's cells instead.
 */
export async function bookOntoProject(input: BookingInput): Promise<void> {
    const organization = requireOrganizationId();
    const plan = bookingPlan(input.monday, input.hoursPerWeek, input.weeks);
    try {
        await api.createAllocation(
            {
                member_id: input.memberId,
                total_seconds: plan.total_seconds,
                starts_on: plan.starts_on,
                ends_on: plan.ends_on,
            },
            { params: { organization, project: input.projectId } }
        );
        return;
    } catch (error) {
        if (!isApiValidationError(error) || !error.response?.data?.errors?.member_id) {
            throw error;
        }
    }

    const projectPlan = await api.getProjectPlan({
        params: { organization, project: input.projectId },
        queries: { from: plan.starts_on, to: plan.ends_on },
    });
    const line = projectPlan.data.lines.find((candidate) => candidate.member_id === input.memberId);
    if (!line) {
        throw new Error('The plan line of the person was not found');
    }
    await api.upsertPlanCells(
        { cells: bookingCells(line, plan) },
        { params: { organization, project: input.projectId } }
    );
}

export function useBookOntoProjectMutation() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    return useMutation({
        mutationFn: (input: BookingInput) =>
            handleApiRequestNotifications(
                () => bookOntoProject(input),
                'Booked onto the project',
                'Failed to book onto the project'
            ),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['resourcing-team'] });
            queryClient.invalidateQueries({ queryKey: ['project-plan'] });
        },
    });
}
