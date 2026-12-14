<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChevronRightIcon } from '@heroicons/vue/20/solid';
import { Button } from '@/packages/ui/src/Buttons';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { TimesheetDay, TimesheetDayStatus } from '@/packages/api/src';
import TimesheetDayStatusBadge from '@/Components/Timesheet/TimesheetDayStatusBadge.vue';
import {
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
</script>

<template>
    <div
        data-testid="approval_week"
        class="rounded-lg border border-card-border bg-card-background overflow-hidden">
        <div
            class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-card-background-separator">
            <div>
                <p class="text-sm font-semibold text-text-primary">{{ group.memberName }}</p>
                <p class="text-xs text-text-tertiary">
                    Week of {{ dayjs(group.weekStart).format('D MMM YYYY') }} &middot;
                    {{ group.days.length }} {{ group.days.length === 1 ? 'day' : 'days' }} &middot;
                    {{ formatDuration(group.trackedSeconds) }}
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
                <Button
                    v-if="canApprove"
                    size="sm"
                    :disabled="busy"
                    data-testid="approval_approve_week"
                    @click="emit('approve', group.days)">
                    Approve {{ group.days.length === 1 ? 'day' : 'week' }}
                </Button>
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
                        class="flex flex-1 items-center gap-2 text-left text-sm text-text-primary min-w-0"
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
                        <TimesheetDayStatusBadge :day="day" class="ml-2" />
                        <span
                            v-if="day.comment"
                            class="truncate text-xs text-text-tertiary"
                            :title="day.comment"
                            >“{{ day.comment }}”</span
                        >
                    </button>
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
                    <Button
                        v-if="canApprove && group.days.length > 1"
                        variant="ghost"
                        size="xs"
                        :disabled="busy"
                        data-testid="approval_approve_day"
                        @click="emit('approve', [day])">
                        Approve
                    </Button>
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
