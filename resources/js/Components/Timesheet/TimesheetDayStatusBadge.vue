<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircleIcon, ClockIcon, ArrowUturnLeftIcon } from '@heroicons/vue/16/solid';
import type { TimesheetDay } from '@/packages/api/src';
import { timesheetDayStatusLabels } from '@/utils/timesheet/useTimesheetApproval';

const props = defineProps<{
    day: TimesheetDay;
}>();

const tone = computed(
    () =>
        ({
            submitted: 'text-amber-600 dark:text-amber-400 bg-amber-500/10',
            approved: 'text-green-600 dark:text-green-400 bg-green-500/10',
            returned: 'text-red-600 dark:text-red-400 bg-red-500/10',
        })[props.day.status]
);

const icon = computed(
    () =>
        ({
            submitted: ClockIcon,
            approved: CheckCircleIcon,
            returned: ArrowUturnLeftIcon,
        })[props.day.status]
);

const title = computed(() => {
    if (props.day.status === 'returned' && props.day.comment) {
        return `Returned: ${props.day.comment}`;
    }
    if (props.day.reviewed_by_name && props.day.status !== 'submitted') {
        return `${timesheetDayStatusLabels[props.day.status]} by ${props.day.reviewed_by_name}`;
    }
    return timesheetDayStatusLabels[props.day.status];
});
</script>

<template>
    <span
        data-testid="timesheet_day_status"
        :title="title"
        class="inline-flex items-center gap-1 rounded px-1.5 py-px text-[11px] font-medium"
        :class="tone">
        <component :is="icon" class="w-3 h-3" />
        {{ timesheetDayStatusLabels[day.status] }}
    </span>
</template>
