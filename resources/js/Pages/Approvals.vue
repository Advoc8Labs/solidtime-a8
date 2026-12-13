<script setup lang="ts">
import { computed, ref } from 'vue';
import { CheckBadgeIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { TabBar, TabBarItem } from '@/packages/ui/src';
import { formatHumanReadableDuration } from '@/packages/ui/src/utils/time';
import ApprovalWeekCard from '@/Components/Approvals/ApprovalWeekCard.vue';
import ApprovalReturnDialog from '@/Components/Approvals/ApprovalReturnDialog.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import type { TimesheetDay, TimesheetDayStatus } from '@/packages/api/src';
import {
    groupTimesheetDays,
    useTimesheetApprovalsQuery,
    useTimesheetReview,
    useTimesheetSummaryQuery,
} from '@/utils/timesheet/useTimesheetApproval';

const activeTab = ref<TimesheetDayStatus>('submitted');
const { data: days, isLoading } = useTimesheetApprovalsQuery(activeTab);
const { data: summary } = useTimesheetSummaryQuery();
const groups = computed(() => groupTimesheetDays(days.value ?? []));

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
function formatDuration(seconds: number): string {
    if (seconds === 0) return '0h';
    return formatHumanReadableDuration(
        seconds,
        organization.value?.interval_format ?? 'hours-minutes',
        organization.value?.number_format ?? 'point'
    );
}

const { approve, sendBack } = useTimesheetReview();
const busy = computed(() => approve.isPending.value || sendBack.isPending.value);

function approveDays(selected: TimesheetDay[]) {
    approve.mutate(selected.map((day) => day.id));
}

const returnOpen = ref(false);
const returning = ref<TimesheetDay[]>([]);
const returnDescription = computed(() => {
    const first = returning.value[0];
    if (!first) return '';
    const count = returning.value.length;
    return `${first.member_name} gets ${count === 1 ? 'this day' : `these ${count} days`} back to fix, and can edit and submit again.`;
});

function askReturn(selected: TimesheetDay[]) {
    returning.value = selected;
    returnOpen.value = true;
}

function confirmReturn(comment: string | null) {
    sendBack.mutate({ dayIds: returning.value.map((day) => day.id), comment });
}

const emptyText = computed(
    () =>
        ({
            submitted: 'Nothing is waiting for your approval.',
            approved: 'No days were approved in the last 8 weeks.',
            returned: 'No days were returned in the last 8 weeks.',
        })[activeTab.value]
);
</script>

<template>
    <AppLayout title="Approvals" data-testid="approvals_view">
        <MainContainer
            class="py-5 border-b border-default-background-separator flex flex-wrap gap-4 justify-between items-center">
            <div class="flex items-center space-x-6">
                <PageTitle :icon="CheckBadgeIcon" title="Approvals"></PageTitle>
                <TabBar v-model="activeTab">
                    <TabBarItem value="submitted">
                        Pending
                        <span v-if="summary?.pending_review_count" class="pl-1"
                            >({{ summary.pending_review_count }})</span
                        >
                    </TabBarItem>
                    <TabBarItem value="approved">Approved</TabBarItem>
                    <TabBarItem value="returned">Returned</TabBarItem>
                </TabBar>
            </div>
            <p v-if="summary?.can_approve_all" class="text-xs text-text-tertiary">
                You can review everyone's timesheet, except your own.
            </p>
        </MainContainer>
        <MainContainer class="py-5">
            <div v-if="isLoading" class="flex justify-center py-12">
                <LoadingSpinner />
            </div>
            <p
                v-else-if="groups.length === 0"
                data-testid="approvals_empty"
                class="py-12 text-center text-sm text-text-tertiary">
                {{ emptyText }}
            </p>
            <div v-else class="space-y-4 max-w-4xl">
                <ApprovalWeekCard
                    v-for="group in groups"
                    :key="group.key"
                    :group="group"
                    :tab="activeTab"
                    :busy="busy"
                    :format-duration="formatDuration"
                    @approve="approveDays"
                    @return="askReturn" />
            </div>
        </MainContainer>
        <ApprovalReturnDialog
            v-model:open="returnOpen"
            :description="returnDescription"
            @confirm="confirmReturn" />
    </AppLayout>
</template>
