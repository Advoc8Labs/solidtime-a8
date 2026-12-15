<script setup lang="ts">
import { type ComputedRef, computed, inject, ref } from 'vue';
import TableRow from '@/Components/TableRow.vue';
import { api, type Report, type Organization } from '@/packages/api/src';
import ReportMoreOptionsDropdown from '@/Components/Common/Report/ReportMoreOptionsDropdown.vue';
import ReportEditModal from '@/Components/Common/Report/ReportEditModal.vue';
import ReportDeleteModal from '@/Components/Common/Report/ReportDeleteModal.vue';
import { REPORT_DELETED, REPORT_DELETE_FAILED } from '@/Components/Common/Report/reportDelete';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import { SecondaryButton } from '@/packages/ui/src';
import { useClipboard } from '@vueuse/core';
import { ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/solid';
import { GlobeAltIcon, LockClosedIcon } from '@heroicons/vue/24/outline';
import { useMutation, useQueryClient } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { formatDateLocalized } from '@/packages/ui/src/utils/time';

const props = defineProps<{
    report: Report;
}>();

const showEditReportModal = ref(false);
const showDeleteReportModal = ref(false);

const { copy, copied, isSupported } = useClipboard({ legacy: true });
const { handleApiRequestNotifications } = useNotificationsStore();
const organization = inject<ComputedRef<Organization | undefined>>('organization');
const dateFormat = computed(() => organization?.value?.date_format);

function openSharableLink() {
    const link = props.report.shareable_link;
    if (link) {
        window.open(link, '_blank')?.focus();
    }
}

const queryClient = useQueryClient();
const deleteReportMutation = useMutation({
    mutationFn: async (reportId: string) => {
        const organizationId = getCurrentOrganizationId();
        if (organizationId === null) {
            throw new Error('No current organization id - update report');
        }
        return await api.deleteReport(undefined, {
            params: {
                organization: organizationId,
                report: reportId,
            },
        });
    },
    onSuccess: () => {
        queryClient.invalidateQueries({
            queryKey: ['reports'],
        });
    },
});
// A8: deleting asks first (the modal), then says what happened.
async function deleteReport() {
    await handleApiRequestNotifications(
        () => deleteReportMutation.mutateAsync(props.report.id),
        REPORT_DELETED,
        REPORT_DELETE_FAILED,
        () => {
            showDeleteReportModal.value = false;
        }
    );
}
</script>

<template>
    <ReportEditModal v-model:show="showEditReportModal" :original-report="report"></ReportEditModal>
    <ReportDeleteModal
        v-model:show="showDeleteReportModal"
        :report="report"
        :deleting="deleteReportMutation.isPending.value"
        @confirm="deleteReport"></ReportDeleteModal>
    <TableRow>
        <div
            class="whitespace-nowrap min-w-0 flex items-center space-x-5 3xl:pl-12 py-4 pr-3 text-sm font-medium text-text-primary pl-4 sm:pl-6 lg:pl-8 3xl:pl-12">
            <span class="overflow-ellipsis overflow-hidden">
                {{ report.name }}
            </span>
        </div>
        <div class="whitespace-nowrap min-w-0 px-3 py-4 text-sm text-text-secondary">
            <span class="overflow-ellipsis overflow-hidden">
                {{ report.description }}
            </span>
        </div>
        <div class="whitespace-nowrap px-3 py-4 text-sm text-text-secondary">
            {{ formatDateLocalized(report.created_at, dateFormat) }}
        </div>
        <div
            class="whitespace-nowrap px-3 py-4 text-sm text-text-secondary flex items-center gap-1.5">
            <GlobeAltIcon v-if="report.is_public" class="w-4 h-4 shrink-0 text-text-tertiary" />
            <LockClosedIcon v-else class="w-4 h-4 shrink-0 text-text-tertiary" />
            <span>{{ report.is_public ? 'Public' : 'Private' }}</span>
        </div>
        <div class="whitespace-nowrap px-3 py-4 text-sm text-text-secondary">
            <!-- A8: a private report has no link, so nothing expires -->
            <span v-if="!report.is_public" aria-label="Not applicable">–</span>
            <span v-else-if="report.public_until">
                {{ formatDateLocalized(report.public_until, dateFormat) }}
            </span>
            <span v-else>Never</span>
        </div>
        <div class="whitespace-nowrap px-3 flex items-center text-sm text-text-secondary">
            <div v-if="report.shareable_link" class="space-x-2 flex items-center">
                <SecondaryButton v-if="isSupported" @click="copy(report.shareable_link)">
                    <span v-if="!copied">Copy URL</span>
                    <span v-else>Copied!</span>
                </SecondaryButton>
                <!-- A8: icon-only button gets a name and a hint (IconButton drops @click, so Hint directly) -->
                <Hint text="Open public report in new tab">
                    <button
                        type="button"
                        aria-label="Open public report in new tab"
                        data-testid="report_open_public_link"
                        class="outline-0 focus-visible:ring-2 w-6 h-6 flex items-center justify-center rounded focus-visible:ring-ring"
                        @click="openSharableLink">
                        <ArrowTopRightOnSquareIcon
                            class="w-4 text-text-tertiary hover:text-text-secondary transition"
                            aria-hidden="true"></ArrowTopRightOnSquareIcon>
                    </button>
                </Hint>
            </div>
            <span v-else> -- </span>
        </div>
        <div
            class="relative whitespace-nowrap flex items-center pl-3 text-right text-sm font-medium pr-4 sm:pr-6 lg:pr-8 3xl:pr-12">
            <ReportMoreOptionsDropdown
                :report="report"
                @edit="showEditReportModal = true"
                @delete="showDeleteReportModal = true"></ReportMoreOptionsDropdown>
        </div>
    </TableRow>
</template>

<style scoped></style>
