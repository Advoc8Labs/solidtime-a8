<script setup lang="ts">
import { TONE_BAR_CLASS, TONE_TEXT_CLASS, formatPercent, type CapUsage } from './utilizationReport';

/** Contract cap usage as a small bar. Renders nothing without a cap. */
defineProps<{
    usage: CapUsage | null;
}>();
</script>

<template>
    <div
        v-if="usage"
        class="mt-1 flex items-center gap-1.5"
        :title="usage.label"
        data-testid="utilization_cap">
        <div class="h-1.5 w-20 rounded-full bg-tertiary overflow-hidden">
            <div
                class="h-full rounded-full"
                :class="TONE_BAR_CLASS[usage.tone]"
                :style="{ width: `${usage.barPercent}%` }"></div>
        </div>
        <span class="text-[10.5px] font-normal tabular-nums" :class="TONE_TEXT_CLASS[usage.tone]"
            >cap {{ formatPercent(usage.percent) }}</span
        >
    </div>
</template>
