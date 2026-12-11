import { useQueryClient } from '@tanstack/vue-query';
import { api } from '@/packages/api/src';
import type {
    CommitPlanImportBody,
    CopyProjectPlanBody,
    PlanImportDateFormat,
    PlanImportPreview,
    PlanImportPreviewBody,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';

function organizationId(): string {
    const id = getCurrentOrganizationId();
    if (!id) throw new Error('No organization');
    return id;
}

export interface PlanImportSource {
    file: File | null;
    csv: string;
    dateFormat: PlanImportDateFormat;
    firstWeek: string | null;
}

/**
 * Requests of the import and copy dialogs. Successful writes refresh every cached plan, the Team view and the
 * project members (imports add people to the project).
 */
export function usePlanImport() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function refresh() {
        queryClient.invalidateQueries({ queryKey: ['project-plan'] });
        queryClient.invalidateQueries({ queryKey: ['resourcing-team'] });
        queryClient.invalidateQueries({ queryKey: ['projectMembers'] });
    }

    async function preview(
        projectId: string,
        source: PlanImportSource
    ): Promise<PlanImportPreview> {
        // Sent as multipart form data; only the fields that are set
        const body: PlanImportPreviewBody = { date_format: source.dateFormat };
        if (source.file) {
            body.file = source.file;
        } else {
            body.csv = source.csv;
        }
        if (source.firstWeek) {
            body.first_week = source.firstWeek;
        }
        const response = await handleApiRequestNotifications(
            () =>
                api.previewPlanImport(body, {
                    params: { organization: organizationId(), project: projectId },
                }),
            undefined,
            'The sheet could not be read'
        );
        return response.data;
    }

    async function commit(projectId: string, body: CommitPlanImportBody): Promise<number> {
        const response = await handleApiRequestNotifications(
            () =>
                api.commitPlanImport(body, {
                    params: { organization: organizationId(), project: projectId },
                }),
            undefined,
            'The import failed'
        );
        refresh();
        return response.data.length;
    }

    async function copy(
        projectId: string,
        sourceProjectId: string,
        body: CopyProjectPlanBody
    ): Promise<number> {
        const response = await handleApiRequestNotifications(
            () =>
                api.copyProjectPlan(body, {
                    params: {
                        organization: organizationId(),
                        project: projectId,
                        source: sourceProjectId,
                    },
                }),
            undefined,
            'The plan could not be copied'
        );
        refresh();
        return response.data.length;
    }

    return { preview, commit, copy };
}
