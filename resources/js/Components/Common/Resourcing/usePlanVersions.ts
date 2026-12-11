import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref, toValue, type MaybeRefOrGetter } from 'vue';
import { api } from '@/packages/api/src';
import type {
    ClientSignoff,
    CreatePlanVersionBody,
    PlanVersion,
    PlanVersionDetail,
    ProjectPlan,
    UpdateProjectPlanBody,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import {
    linesToFit,
    needsShiftDialog,
    needsWindowSaveAfterShift,
    planWindowChange,
    type PlanShiftChoice,
    type PlanWindowChange,
} from './planVersions';
import type { usePlanEditor } from './useProjectPlan';

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

export function planVersionsKey(projectId: string) {
    return ['project-plan-versions', getCurrentOrganizationId(), projectId] as const;
}

/** The project's versions, newest first. */
export function usePlanVersionsQuery(
    projectId: MaybeRefOrGetter<string>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => planVersionsKey(toValue(projectId))),
        queryFn: async () => {
            const response = await api.getPlanVersions({
                params: { organization: requireOrganizationId(), project: toValue(projectId) },
            });
            return response.data;
        },
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        staleTime: 1000 * 15,
    });
    const versions = computed<PlanVersion[]>(() => query.data.value ?? []);
    return { ...query, versions };
}

/** One version with its diff against the previous version. Snapshots and that diff never change. */
export function usePlanVersionQuery(
    projectId: MaybeRefOrGetter<string>,
    versionId: MaybeRefOrGetter<string | null>
) {
    const query = useQuery({
        queryKey: computed(() => [
            ...planVersionsKey(toValue(projectId)),
            toValue(versionId),
            'previous',
        ]),
        queryFn: async () => {
            const response = await api.getPlanVersion({
                params: {
                    organization: requireOrganizationId(),
                    project: toValue(projectId),
                    version: toValue(versionId)!,
                },
                queries: { compare: 'previous' },
            });
            return response.data;
        },
        enabled: () => !!getCurrentOrganizationId() && !!toValue(versionId),
        staleTime: Infinity,
    });
    const version = computed<PlanVersionDetail | null>(() => query.data.value ?? null);
    return { ...query, version };
}

/**
 * Approve, save as change, discard and client sign-off. Every write refreshes the plan (all ranges, and the
 * Tracking tab's plan-based data with the `project-plan` prefix) and the version history.
 */
export function usePlanVersionActions(projectId: MaybeRefOrGetter<string>) {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function params<T extends Record<string, string>>(extra: T) {
        return { params: { organization: requireOrganizationId(), ...extra } };
    }

    function refresh() {
        void queryClient.invalidateQueries({ queryKey: ['project-plan'] });
        void queryClient.invalidateQueries({ queryKey: ['project-plan-versions'] });
    }

    /** What "Save as change" would record: the latest version against the live plan. Not cached. */
    async function fetchLiveDiff(versionId: string): Promise<PlanVersionDetail> {
        const response = await api.getPlanVersion({
            params: {
                organization: requireOrganizationId(),
                project: toValue(projectId),
                version: versionId,
            },
            queries: { compare: 'live' },
        });
        return response.data;
    }

    async function approve() {
        const response = await handleApiRequestNotifications(
            () => api.approveProjectPlan(undefined, params({ project: toValue(projectId) })),
            'Plan approved. Baseline v0 saved.',
            'Failed to approve the plan'
        );
        refresh();
        return response.data;
    }

    async function saveChange(body: CreatePlanVersionBody) {
        const response = await handleApiRequestNotifications(
            () => api.createPlanVersion(body, params({ project: toValue(projectId) })),
            undefined,
            'Failed to save the change'
        );
        refresh();
        return response.data;
    }

    async function discard() {
        const response = await handleApiRequestNotifications(
            () => api.revertProjectPlan(undefined, params({ project: toValue(projectId) })),
            undefined,
            'Failed to discard the changes'
        );
        refresh();
        return response;
    }

    async function updateSignoff(version: Pick<PlanVersion, 'id'>, clientSignoff: ClientSignoff) {
        const response = await handleApiRequestNotifications(
            () =>
                api.updatePlanVersion(
                    { client_signoff: clientSignoff },
                    params({ version: version.id })
                ),
            'Sign-off updated',
            'Failed to update the sign-off'
        );
        refresh();
        return response.data;
    }

    return { fetchLiveDiff, approve, saveChange, discard, updateSignoff };
}

type WindowEditor = Pick<ReturnType<typeof usePlanEditor>, 'updateWindow' | 'shiftAll' | 'fitAll'>;

/**
 * "Dates moved" (R7): saving new project dates on a plan with lines first asks what to do with the hours.
 * `save` is the handler for `PlanProjectWindow`'s save event; the dialog binds the rest.
 */
export function usePlanShiftFlow(plan: MaybeRefOrGetter<ProjectPlan | null>, editor: WindowEditor) {
    const show = ref(false);
    const busy = ref(false);
    const body = ref<UpdateProjectPlanBody | null>(null);
    const change = ref<PlanWindowChange | null>(null);

    const fitCount = computed(() => linesToFit(toValue(plan)?.lines ?? []).length);

    function save(next: UpdateProjectPlanBody) {
        const current = toValue(plan);
        if (!current || !needsShiftDialog(current, next)) {
            editor.updateWindow(next).catch(() => undefined);
            return;
        }
        body.value = next;
        change.value = planWindowChange(current.project, next);
        show.value = true;
    }

    async function confirm(choice: PlanShiftChoice) {
        const current = toValue(plan);
        const next = body.value;
        const windowChange = change.value;
        if (!current || !next || !windowChange || busy.value) return;
        busy.value = true;
        let done = 0;
        try {
            if (choice === 'shift' && windowChange.weeks) {
                await editor.shiftAll(windowChange.weeks);
                done++;
                if (needsWindowSaveAfterShift(current.project, next, windowChange.weeks)) {
                    await editor.updateWindow(next);
                }
            } else if (choice === 'fit' && windowChange.to.starts_on && windowChange.to.ends_on) {
                await editor.updateWindow(next);
                done++;
                await editor.fitAll(
                    linesToFit(current.lines),
                    windowChange.to.starts_on,
                    windowChange.to.ends_on
                );
            } else {
                await editor.updateWindow(next);
            }
            show.value = false;
        } catch {
            // The editor showed the error. Keep the dialog open to retry only if nothing was saved yet.
            if (done > 0) show.value = false;
        } finally {
            busy.value = false;
        }
    }

    return { show, busy, change, fitCount, save, confirm };
}
