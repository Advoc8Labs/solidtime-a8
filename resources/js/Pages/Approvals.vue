<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { CheckBadgeIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    TabBar,
    TabBarItem,
} from '@/packages/ui/src';
import { formatHumanReadableDuration } from '@/packages/ui/src/utils/time';
import ApprovalWeekCard from '@/Components/Approvals/ApprovalWeekCard.vue';
import ApprovalReturnDialog from '@/Components/Approvals/ApprovalReturnDialog.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import type { TimesheetDay, TimesheetDayStatus } from '@/packages/api/src';
import {
    dayCountLabel,
    groupTimesheetDays,
    mergeTimesheetDays,
    peopleInTimesheetDays,
    useTimesheetApprovalsQuery,
    useTimesheetReopenRequestsQuery,
    useTimesheetReview,
    useTimesheetSummaryQuery,
} from '@/utils/timesheet/useTimesheetApproval';

// Links such as the "asks you to reopen" notification open a tab with ?tab=approved, and
// A8: &member=<id> to show only that person
const query = new URLSearchParams(window.location.search);
function initialTab(): TimesheetDayStatus {
    const tab = query.get('tab');
    return tab === 'approved' || tab === 'returned' ? tab : 'submitted';
}

const activeTab = ref<TimesheetDayStatus>(initialTab());
const { data: days, isLoading } = useTimesheetApprovalsQuery(activeTab);
const { data: reopenRequests, isLoading: reopenRequestsLoading } =
    useTimesheetReopenRequestsQuery();
const { data: summary } = useTimesheetSummaryQuery();

// A8: open reopen requests are on the Approved tab however old the day is, and come first there
const tabDays = computed(() =>
    activeTab.value === 'approved'
        ? mergeTimesheetDays(days.value ?? [], reopenRequests.value ?? [])
        : (days.value ?? [])
);
const reopenRequestCount = computed(() => reopenRequests.value?.length ?? 0);

// A8: filter by person, on every tab
const ALL = 'all';
const memberFilter = ref<string>(query.get('member') ?? ALL);
// Names of everyone seen on any tab, so a chosen person stays in the list on tabs where they have
// nothing
const knownPeople = ref(new Map<string, string>());
watch(
    tabDays,
    (list) => {
        for (const person of peopleInTimesheetDays(list)) {
            knownPeople.value.set(person.id, person.name);
        }
    },
    { immediate: true }
);
const people = computed(() => {
    const list = peopleInTimesheetDays(tabDays.value);
    const chosen = memberFilter.value;
    const chosenName = knownPeople.value.get(chosen);
    if (chosen !== ALL && chosenName && !list.some((person) => person.id === chosen)) {
        list.push({ id: chosen, name: chosenName });
    }
    return list;
});
// A person from a link who is not in the list (e.g. the request was already handled): show everyone
watch([isLoading, reopenRequestsLoading, people], () => {
    if (
        !isLoading.value &&
        !reopenRequestsLoading.value &&
        memberFilter.value !== ALL &&
        !people.value.some((person) => person.id === memberFilter.value)
    ) {
        memberFilter.value = ALL;
    }
});
const filteredDays = computed(() =>
    memberFilter.value === ALL
        ? tabDays.value
        : tabDays.value.filter((day) => day.member_id === memberFilter.value)
);
const chosenName = computed(
    () => people.value.find((person) => person.id === memberFilter.value)?.name
);

// Pending: oldest first (a queue). Approved and returned: history, newest first.
const groups = computed(() =>
    activeTab.value === 'submitted'
        ? groupTimesheetDays(filteredDays.value, 'asc')
        : groupTimesheetDays(filteredDays.value, 'desc', activeTab.value === 'approved')
);

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
function formatDuration(seconds: number): string {
    if (seconds === 0) return '0h';
    return formatHumanReadableDuration(
        seconds,
        organization.value?.interval_format ?? 'hours-minutes',
        organization.value?.number_format ?? 'point'
    );
}

const { approve, undoApprove, sendBack, reopen } = useTimesheetReview();
const busy = computed(
    () =>
        approve.isPending.value ||
        undoApprove.isPending.value ||
        sendBack.isPending.value ||
        reopen.isPending.value
);

function approveDays(selected: TimesheetDay[]) {
    approve.mutate(selected.map((day) => day.id));
}

// One dialog asks for the comment both when returning submitted days (required) and when
// reopening approved ones (optional)
const returnOpen = ref(false);
const returnMode = ref<'return' | 'reopen'>('return');
const returning = ref<TimesheetDay[]>([]);
const returnName = computed(() => returning.value[0]?.member_name ?? '');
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
    } else if (comment !== null) {
        sendBack.mutate({ dayIds, comment });
    }
}

const emptyText = computed(() => {
    if (memberFilter.value !== ALL && chosenName.value) {
        return {
            submitted: `Nothing from ${chosenName.value} is waiting for your approval.`,
            approved: `No days of ${chosenName.value} were approved in the last 8 weeks.`,
            returned: `No days of ${chosenName.value} were returned in the last 8 weeks.`,
        }[activeTab.value];
    }
    return {
        submitted: 'Nothing is waiting for your approval.',
        approved: 'No days were approved in the last 8 weeks.',
        returned: 'No days were returned in the last 8 weeks.',
    }[activeTab.value];
});
</script>

<template>
    <AppLayout title="Approvals" data-testid="approvals_view">
        <MainContainer
            class="py-5 border-b border-default-background-separator flex flex-wrap gap-4 justify-between items-center">
            <div class="flex items-center space-x-6">
                <div>
                    <PageTitle :icon="CheckBadgeIcon" title="Approvals"></PageTitle>
                    <p
                        v-if="summary?.is_approver && !summary?.can_approve_all"
                        data-testid="approvals_scope"
                        class="pt-0.5 text-xs text-text-tertiary">
                        You review the people who report to you.
                    </p>
                </div>
                <TabBar v-model="activeTab">
                    <TabBarItem value="submitted">
                        Pending
                        <span v-if="summary?.pending_review_count" class="pl-1"
                            >({{ summary.pending_review_count }})</span
                        >
                    </TabBarItem>
                    <TabBarItem value="approved">
                        Approved
                        <span
                            v-if="reopenRequestCount"
                            data-testid="approvals_reopen_request_count"
                            class="pl-1 text-amber-600 dark:text-amber-400"
                            >({{ dayCountLabel(reopenRequestCount) }} to reopen)</span
                        >
                    </TabBarItem>
                    <TabBarItem value="returned">Returned</TabBarItem>
                </TabBar>
            </div>
            <div class="flex items-center gap-4">
                <p v-if="summary?.can_approve_all" class="text-xs text-text-tertiary">
                    You can review everyone's timesheet, except your own.
                </p>
                <Select v-model="memberFilter">
                    <SelectTrigger
                        size="sm"
                        class="w-44"
                        aria-label="Person"
                        data-testid="approvals_person_filter">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ALL">Everyone</SelectItem>
                        <SelectItem v-for="person in people" :key="person.id" :value="person.id">
                            {{ person.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>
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
            :name="returnName"
            :description="returnDescription"
            :mode="returnMode"
            @confirm="confirmReturn" />
    </AppLayout>
</template>
