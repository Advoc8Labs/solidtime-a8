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

// Links such as the "asks you to reopen" notification open a tab with ?tab=approved
function initialTab(): TimesheetDayStatus {
    const tab = new URLSearchParams(window.location.search).get('tab');
    return tab === 'approved' || tab === 'returned' ? tab : 'submitted';
}

const activeTab = ref<TimesheetDayStatus>(initialTab());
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

const { approve, sendBack, reopen } = useTimesheetReview();
const busy = computed(
    () => approve.isPending.value || sendBack.isPending.value || reopen.isPending.value
);

function approveDays(selected: TimesheetDay[]) {
    approve.mutate(selected.map((day) => day.id));
}

// One dialog asks for the optional comment both when returning submitted days and when
// reopening approved ones
const returnOpen = ref(false);
const returnMode = ref<'return' | 'reopen'>('return');
const returning = ref<TimesheetDay[]>([]);
const returnDescription = computed(() => {
    const first = returning.value[0];
    if (!first) return '';
    const count = returning.value.length;
    const which = count === 1 ? 'this day' : `these ${count} days`;
    return returnMode.value === 'reopen'
        ? `${first.member_name} gets ${which} back unlocked, and can edit and submit again for approval.`
        : `${first.member_name} gets ${which} back to fix, and can edit and submit again.`;
});

function askReturn(selected: TimesheetDay[]) {
    returning.value = selected;
    returnMode.value = 'return';
    returnOpen.value = true;
}

function askReopen(selected: TimesheetDay[]) {
    returning.value = selected;
    returnMode.value = 'reopen';
    returnOpen.value = true;
}

function confirmReturn(comment: string | null) {
    const dayIds = returning.value.map((day) => day.id);
    if (returnMode.value === 'reopen') {
        reopen.mutate({ dayIds, comment });
    } else {
        sendBack.mutate({ dayIds, comment });
    }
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
                    @return="askReturn"
                    @reopen="askReopen" />
            </div>
        </MainContainer>
        <ApprovalReturnDialog
            v-model:open="returnOpen"
            :description="returnDescription"
            :mode="returnMode"
            @confirm="confirmReturn" />
    </AppLayout>
</template>
