<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircleIcon, ClockIcon, ArrowUturnLeftIcon } from '@heroicons/vue/16/solid';
import type { TimesheetDay } from '@/packages/api/src';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import {
    timesheetDayStatusHint,
    timesheetDayStatusLabels,
} from '@/utils/timesheet/useTimesheetApproval';

defineOptions({ inheritAttrs: false });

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

// A8: who reviewed the day, when, and the return comment, in a hint that also opens on keyboard
// focus (a title="" on a span never reached keyboard or touch users)
const hint = computed(() => timesheetDayStatusHint(props.day));
</script>

<template>
    <Hint v-if="hint" :text="hint" focusable>
        <span
            v-bind="$attrs"
            data-testid="timesheet_day_status"
            class="inline-flex items-center gap-1 rounded px-1.5 py-px text-[11px] font-medium"
            :class="tone">
            <component :is="icon" class="w-3 h-3" />
            {{ timesheetDayStatusLabels[day.status] }}
        </span>
    </Hint>
    <span
        v-else
        v-bind="$attrs"
        data-testid="timesheet_day_status"
        class="inline-flex items-center gap-1 rounded px-1.5 py-px text-[11px] font-medium"
        :class="tone">
        <component :is="icon" class="w-3 h-3" />
        {{ timesheetDayStatusLabels[day.status] }}
    </span>
</template>
