<script setup lang="ts">
import { ArrowUturnLeftIcon } from '@heroicons/vue/20/solid';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { TimesheetDay } from '@/packages/api/src';

defineProps<{
    days: TimesheetDay[];
}>();

const dayjs = getDayJsInstance();
</script>

<template>
    <div
        data-testid="timesheet_returned_banner"
        class="mx-2 sm:mx-4 lg:mx-6 mb-4 rounded-lg border border-red-500/30 bg-red-500/5 px-4 py-3">
        <div class="flex items-start gap-3">
            <ArrowUturnLeftIcon class="w-5 h-5 shrink-0 text-red-500 mt-px" />
            <div class="space-y-1.5 text-sm">
                <p class="font-medium text-text-primary">
                    {{ days.length === 1 ? 'A day was' : `${days.length} days were` }} returned to
                    you. Fix the time and submit again.
                </p>
                <ul class="space-y-1 text-text-secondary">
                    <li v-for="day in days" :key="day.id">
                        <span class="font-medium text-text-primary">{{
                            dayjs(day.date).format('ddd D MMM')
                        }}</span>
                        <template v-if="day.reviewed_by_name">
                            &middot; {{ day.reviewed_by_name }}</template
                        >
                        <template v-if="day.comment">: “{{ day.comment }}”</template>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
