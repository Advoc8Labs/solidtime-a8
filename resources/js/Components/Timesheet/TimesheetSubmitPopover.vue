<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { PaperAirplaneIcon } from '@heroicons/vue/16/solid';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src/popover';
import { Button } from '@/packages/ui/src/Buttons';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { TimesheetDay } from '@/packages/api/src';
import TimesheetDayStatusBadge from '@/Components/Timesheet/TimesheetDayStatusBadge.vue';
import { isTimesheetDayLocked } from '@/utils/timesheet/useTimesheetApproval';

const props = defineProps<{
    weekDays: string[];
    todayDate: string;
    dayTotals: number[];
    timesheetDays: Record<string, TimesheetDay>;
    approverName: string | null;
    formatDuration: (seconds: number) => string;
    busy: boolean;
}>();

const emit = defineEmits<{
    (e: 'submit', dates: string[]): void;
    (e: 'withdraw', dates: string[]): void;
    (e: 'requestReopen', dates: string[]): void;
}>();

const dayjs = getDayJsInstance();
const open = ref(false);
const selected = ref<string[]>([]);

// The server takes days up to a week ahead, e.g. to submit before a holiday
const latestSubmittable = computed(() => dayjs(props.todayDate).add(7, 'day').format('YYYY-MM-DD'));

function canSelect(day: string): boolean {
    return !isTimesheetDayLocked(props.timesheetDays[day]) && day <= latestSubmittable.value;
}

const submittable = computed(() => props.weekDays.filter(canSelect));
const submittedDays = computed(() =>
    props.weekDays.filter((day) => props.timesheetDays[day]?.status === 'submitted')
);
const pendingCount = computed(
    () =>
        props.weekDays.filter(
            (day, index) =>
                canSelect(day) && day <= props.todayDate && (props.dayTotals[index] ?? 0) > 0
        ).length
);

// Preselect the days up to today that have time and are not submitted yet
watch(open, (isOpen) => {
    if (isOpen) {
        selected.value = props.weekDays.filter(
            (day, index) =>
                canSelect(day) && day <= props.todayDate && (props.dayTotals[index] ?? 0) > 0
        );
    }
});

function toggle(day: string) {
    selected.value = selected.value.includes(day)
        ? selected.value.filter((d) => d !== day)
        : [...selected.value, day];
}

const allSelected = computed(
    () => submittable.value.length > 0 && submittable.value.every((d) => selected.value.includes(d))
);

function toggleAll() {
    selected.value = allSelected.value ? [] : [...submittable.value];
}

function submit() {
    if (selected.value.length === 0) return;
    emit('submit', [...selected.value].sort());
    open.value = false;
}

function withdrawAll() {
    emit('withdraw', submittedDays.value);
    open.value = false;
}

// Withdrawing one day keeps the list open, so more days can be withdrawn or submitted
function withdrawDay(day: string) {
    selected.value = selected.value.filter((d) => d !== day);
    emit('withdraw', [day]);
}

function requestReopen(day: string) {
    emit('requestReopen', [day]);
    open.value = false;
}
</script>

<template>
    <Popover v-model:open="open">
        <PopoverTrigger as-child>
            <Button size="sm" data-testid="timesheet_submit_button" :disabled="busy">
                <PaperAirplaneIcon />
                Submit timesheet
                <span
                    v-if="pendingCount > 0"
                    class="ml-0.5 rounded-full bg-white/20 px-1.5 text-[11px] leading-4">
                    {{ pendingCount }}
                </span>
            </Button>
        </PopoverTrigger>
        <PopoverContent class="w-[26rem] p-0" align="end">
            <div class="px-4 pt-3 pb-2 border-b border-default-background-separator">
                <p class="text-sm font-semibold text-text-primary">Submit timesheet</p>
                <p class="text-xs text-text-tertiary mt-0.5">
                    <template v-if="approverName"
                        >Goes to {{ approverName }} for approval.</template
                    >
                    <template v-else>No approver is set for you, an admin will review it.</template>
                    Submitted days are locked until you withdraw them or they are returned. To
                    change an approved day, ask to reopen it.
                </p>
            </div>
            <div class="py-1">
                <label
                    class="flex items-center gap-3 px-4 py-1.5 text-xs text-text-secondary cursor-pointer hover:bg-tertiary">
                    <input
                        type="checkbox"
                        class="h-4 w-4 rounded bg-card-background border-input-border text-accent-500/80 focus:ring-ring/50"
                        :checked="allSelected"
                        :disabled="submittable.length === 0"
                        @change="toggleAll" />
                    Select all
                </label>
                <div
                    v-for="(day, index) in weekDays"
                    :key="day"
                    class="flex items-center gap-2 pr-3"
                    :class="canSelect(day) ? 'hover:bg-tertiary' : ''">
                    <label
                        data-testid="timesheet_submit_day"
                        class="flex flex-1 items-center gap-3 pl-4 py-1.5 text-sm min-w-0"
                        :class="
                            canSelect(day)
                                ? 'cursor-pointer text-text-primary'
                                : 'text-text-tertiary'
                        ">
                        <input
                            type="checkbox"
                            class="h-4 w-4 rounded bg-card-background border-input-border text-accent-500/80 focus:ring-ring/50 disabled:opacity-40"
                            :checked="
                                selected.includes(day) || isTimesheetDayLocked(timesheetDays[day])
                            "
                            :disabled="!canSelect(day)"
                            @change="toggle(day)" />
                        <span class="flex-1">{{ dayjs(day).format('ddd D MMM') }}</span>
                        <TimesheetDayStatusBadge
                            v-if="timesheetDays[day]"
                            :day="timesheetDays[day]" />
                        <span class="w-14 text-right tabular-nums text-xs text-text-secondary">
                            {{ formatDuration(dayTotals[index] ?? 0) }}
                        </span>
                    </label>
                    <span class="w-24 flex justify-end">
                        <Button
                            v-if="timesheetDays[day]?.status === 'submitted'"
                            variant="ghost"
                            size="xs"
                            :disabled="busy"
                            data-testid="timesheet_withdraw_day"
                            @click="withdrawDay(day)">
                            Withdraw
                        </Button>
                        <Button
                            v-else-if="timesheetDays[day]?.status === 'approved'"
                            variant="ghost"
                            size="xs"
                            :disabled="busy"
                            data-testid="timesheet_request_reopen_day"
                            @click="requestReopen(day)">
                            Ask to reopen
                        </Button>
                    </span>
                </div>
            </div>
            <div
                class="flex items-center justify-between gap-2 px-4 py-2.5 border-t border-default-background-separator">
                <Button
                    v-if="submittedDays.length > 0"
                    variant="ghost"
                    size="sm"
                    data-testid="timesheet_withdraw_button"
                    :disabled="busy"
                    @click="withdrawAll">
                    Withdraw
                    {{ submittedDays.length === 1 ? 'day' : `all ${submittedDays.length} days` }}
                </Button>
                <span v-else></span>
                <Button
                    size="sm"
                    data-testid="timesheet_submit_confirm"
                    :disabled="selected.length === 0 || busy"
                    @click="submit">
                    Submit
                    {{ selected.length === 1 ? '1 day' : `${selected.length} days` }}
                </Button>
            </div>
        </PopoverContent>
    </Popover>
</template>
