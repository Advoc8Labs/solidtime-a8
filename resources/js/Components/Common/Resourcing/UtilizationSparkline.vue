<script setup lang="ts">
import { computed } from 'vue';
import { sparkline } from './utilizationReport';

/** A small trend of utilization by month with a dashed target line. */
const props = defineProps<{
    values: (number | null)[];
    target: number | null;
    label: string;
}>();

const line = computed(() => sparkline(props.values, props.target));
</script>

<template>
    <svg
        :width="line.width"
        :height="line.height"
        :viewBox="`0 0 ${line.width} ${line.height}`"
        role="img"
        :aria-label="label"
        class="shrink-0 overflow-visible"
        data-testid="utilization_sparkline">
        <title>{{ label }}</title>
        <line
            v-if="line.targetY !== null"
            x1="0"
            :x2="line.width"
            :y1="line.targetY"
            :y2="line.targetY"
            class="stroke-text-tertiary"
            stroke-width="1"
            stroke-dasharray="2 2" />
        <polyline
            v-for="(points, index) in line.segments"
            :key="index"
            :points="points"
            fill="none"
            class="stroke-accent-500"
            stroke-width="1.5"
            stroke-linejoin="round"
            stroke-linecap="round" />
        <circle
            v-for="(dot, index) in line.dots"
            :key="`dot-${index}`"
            :cx="dot.x"
            :cy="dot.y"
            r="1.5"
            class="fill-accent-500" />
    </svg>
</template>
