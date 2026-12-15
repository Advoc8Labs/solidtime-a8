<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChevronRightIcon } from '@heroicons/vue/20/solid';
import { ArrowPathIcon } from '@heroicons/vue/16/solid';
import { Button } from '@/packages/ui/src/Buttons';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { TimesheetDay, TimesheetDayStatus } from '@/packages/api/src';
import TimesheetDayStatusBadge from '@/Components/Timesheet/TimesheetDayStatusBadge.vue';
import {
    approveHint,
    formatReviewDate,
    useTimesheetApprovalEntriesQuery,
    type TimesheetWeekGroup,
} from '@/utils/timesheet/useTimesheetApproval';

const props = defineProps<{
    group: TimesheetWeekGroup;
    tab: TimesheetDayStatus;
    busy: boolean;
    formatDuration: (seconds: number) => string;
}>();

const emit = defineEmits<{
    (e: 'approve', days: TimesheetDay[]): void;
    (e: 'return', days: TimesheetDay[]): void;
    (e: 'reopen', days: TimesheetDay[]): void;
}>();

const dayjs = getDayJsInstance();
const expanded = ref<string | null>(null);

const firstDate = computed(() => props.group.days[0]!.date);
const lastDate = computed(() => props.group.days[props.group.days.length - 1]!.date);
const { data: entries, isLoading: entriesLoading } = useTimesheetApprovalEntriesQuery(
    () => props.group.memberId,
    firstDate,
    lastDate,
    () => expanded.value !== null
);

const expandedEntries = computed(() => {
    if (!expanded.value || !entries.value) return [];
    return entries.value.filter(
        (entry) => dayjs(entry.start).format('YYYY-MM-DD') === expanded.value
    );
});

function toggle(date: string) {
    expanded.value = expanded.value === date ? null : date;
}

// Submitted days are approved or returned; approved days can be reopened (e.g. a mistake found
// later), which hands them back to the member; returned days wait for the member
const canApprove = computed(() => props.tab === 'submitted');
const canReturn = computed(() => props.tab === 'submitted');
const canReopen = computed(() => props.tab === 'approved');

// A8: approving locks the days and notifies the person; say so before the click
const approveWeekHint = computed(() =>
    approveHint(props.group.memberName, props.group.days.length)
);
const approveDayHint = computed(() => approveHint(props.group.memberName, 1));

function reopenRequestText(day: TimesheetDay): string {
    const when = day.reopen_requested_at ? ` on ${formatReviewDate(day.reopen_requested_at)}` : '';
    const message = day.reopen_request_message ? `: “${day.reopen_request_message}”` : '.';
    return `${props.group.memberName} asked to reopen this day${when}${message}`;
}
</script>

<template>
    <div
        data-testid="approval_week"
        class="rounded-lg border border-card-border bg-card-background overflow-hidden">
        <div
            class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-card-background-separator">
            <div>
                <p class="flex items-center gap-2 text-sm font-semibold text-text-primary">
                    {{ group.memberName }}
                    <span
                        v-if="group.reopenRequested"
                        data-testid="approval_reopen_requested"
                        class="inline-flex items-center gap-1 rounded px-1.5 py-px text-[11px] font-medium text-amber-600 dark:text-amber-400 bg-amber-500/10">
                        <ArrowPathIcon class="w-3 h-3" />
                        Reopen requested
                    </span>
                </p>
                <p class="text-xs text-text-tertiary">
                    Week of {{ dayjs(group.weekStart).format('D MMM YYYY') }} &middot;
                    {{ group.days.length }} {{ group.days.length === 1 ? 'day' : 'days' }} &middot;
                    {{ formatDuration(group.trackedSeconds) }}
                </p>
                <p
                    v-if="tab === 'returned'"
                    data-testid="approval_waiting"
                    class="text-xs text-text-secondary">
                    Waiting for {{ group.memberName }} to fix and resubmit.
                </p>
            </div>
            <div class="flex items-center gap-2">
                <Button
                    v-if="canReturn"
                    variant="outline"
                    size="sm"
                    :disabled="busy"
                    data-testid="approval_return_week"
                    @click="emit('return', group.days)">
                    Return {{ group.days.length === 1 ? 'day' : 'week' }}
                </Button>
                <Button
                    v-if="canReopen"
                    variant="outline"
                    size="sm"
                    :disabled="busy"
                    data-testid="approval_reopen_week"
                    @click="emit('reopen', group.days)">
                    Reopen {{ group.days.length === 1 ? 'day' : 'week' }}
                </Button>
                <Hint v-if="canApprove" :text="approveWeekHint" :focusable="busy">
                    <Button
                        size="sm"
                        :disabled="busy"
                        data-testid="approval_approve_week"
                        @click="emit('approve', group.days)">
                        Approve {{ group.days.length === 1 ? 'day' : 'week' }}
                    </Button>
                </Hint>
            </div>
        </div>
        <ul>
            <li
                v-for="day in group.days"
                :key="day.id"
                class="border-b border-card-background-separator last:border-b-0">
                <div class="flex items-center gap-3 px-4 py-2">
                    <button
                        type="button"
                        class="flex shrink-0 items-center gap-2 text-left text-sm text-text-primary"
                        :aria-expanded="expanded === day.date"
                        data-testid="approval_day_toggle"
                        @click="toggle(day.date)">
                        <ChevronRightIcon
                            class="w-4 h-4 shrink-0 text-text-tertiary transition"
                            :class="{ 'rotate-90': expanded === day.date }" />
                        <span class="w-28 shrink-0 font-medium">{{
                            dayjs(day.date).format('ddd D MMM')
                        }}</span>
                        <span class="tabular-nums text-text-secondary">{{
                            formatDuration(day.tracked_seconds)
                        }}</span>
                    </button>
                    <!-- A8: outside the toggle button, so the hints can take keyboard focus -->
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <TimesheetDayStatusBadge :day="day" />
                        <Hint v-if="day.comment" :text="day.comment" focusable>
                            <span
                                data-testid="approval_day_comment"
                                class="block max-w-[16rem] truncate text-xs text-text-tertiary sm:max-w-xs"
                                >“{{ day.comment }}”</span
                            >
                        </Hint>
                        <Hint
                            v-if="day.reopen_requested_at"
                            :text="reopenRequestText(day)"
                            focusable>
                            <span
                                data-testid="approval_day_reopen_request"
                                class="inline-flex max-w-[16rem] items-center gap-1 text-xs text-amber-700 dark:text-amber-400 sm:max-w-xs">
                                <ArrowPathIcon class="w-3 h-3 shrink-0" />
                                <span class="min-w-0 truncate">{{
                                    day.reopen_request_message
                                        ? `“${day.reopen_request_message}”`
                                        : 'Reopen requested'
                                }}</span>
                            </span>
                        </Hint>
                    </div>
                    <Button
                        v-if="canReturn && group.days.length > 1"
                        variant="ghost"
                        size="xs"
                        :disabled="busy"
                        @click="emit('return', [day])">
                        Return
                    </Button>
                    <Button
                        v-if="canReopen && group.days.length > 1"
                        variant="ghost"
                        size="xs"
                        :disabled="busy"
                        data-testid="approval_reopen_day"
                        @click="emit('reopen', [day])">
                        Reopen
                    </Button>
                    <Hint
                        v-if="canApprove && group.days.length > 1"
                        :text="approveDayHint"
                        :focusable="busy">
                        <Button
                            variant="ghost"
                            size="xs"
                            :disabled="busy"
                            data-testid="approval_approve_day"
                            @click="emit('approve', [day])">
                            Approve
                        </Button>
                    </Hint>
                </div>
                <div v-if="expanded === day.date" class="bg-secondary/40 px-4 pb-3 pt-1 pl-10">
                    <p v-if="entriesLoading" class="text-xs text-text-tertiary py-1">Loading…</p>
                    <p
                        v-else-if="expandedEntries.length === 0"
                        class="text-xs text-text-tertiary py-1">
                        No time entries on this day.
                    </p>
                    <ul v-else class="space-y-1">
                        <li
                            v-for="entry in expandedEntries"
                            :key="entry.id"
                            data-testid="approval_entry"
                            class="flex items-center gap-2 text-xs">
                            <span
                                class="h-2 w-2 shrink-0 rounded-full"
                                :style="{
                                    backgroundColor:
                                        entry.type === 'break'
                                            ? 'var(--theme-color-icon-default)'
                                            : (entry.project_color ??
                                              'var(--theme-color-icon-default)'),
                                }" />
                            <span class="w-24 shrink-0 tabular-nums text-text-tertiary">
                                {{ dayjs(entry.start).format('HH:mm') }}–{{
                                    entry.end ? dayjs(entry.end).format('HH:mm') : 'now'
                                }}
                            </span>
                            <span class="min-w-0 flex-1 truncate text-text-primary">
                                <template v-if="entry.type === 'break'">Break</template>
                                <template v-else>
                                    {{ entry.project_name ?? 'No project'
                                    }}<template v-if="entry.task_name">
                                        &middot; {{ entry.task_name }}</template
                                    ><span v-if="entry.description" class="text-text-secondary">
                                        &middot; {{ entry.description }}</span
                                    >
                                </template>
                            </span>
                            <span class="tabular-nums text-text-secondary">{{
                                entry.duration !== null ? formatDuration(entry.duration) : 'running'
                            }}</span>
                        </li>
                    </ul>
                </div>
            </li>
        </ul>
    </div>
</template>
