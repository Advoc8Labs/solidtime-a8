<script setup lang="ts">
import { computed, provide } from 'vue';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { BarChart, LineChart } from 'echarts/charts';
import {
    GridComponent,
    LegendComponent,
    MarkAreaComponent,
    TooltipComponent,
} from 'echarts/components';
import VChart, { THEME_KEY } from 'vue-echarts';
import { useCssVariable } from '@/packages/ui/src';
import Card from '@/Components/Common/Card.vue';
import type { PlanTrackingWeek } from '@/packages/api/src';
import { trackingChartOption } from './planTracking';

use([
    CanvasRenderer,
    BarChart,
    LineChart,
    GridComponent,
    LegendComponent,
    MarkAreaComponent,
    TooltipComponent,
]);

provide(THEME_KEY, 'dark');

const props = defineProps<{
    weeks: PlanTrackingWeek[];
    currentWeek: string;
    hasBaseline: boolean;
}>();

const accentColor = useCssVariable('--theme-color-chart');
const labelColor = useCssVariable('--color-text-secondary');
const splitLineColor = useCssVariable('--color-border-secondary');
const tertiaryColor = useCssVariable('--color-text-tertiary');

const option = computed(() =>
    trackingChartOption(props.weeks, props.currentWeek, props.hasBaseline, {
        planned: 'rgba(148, 155, 168, 0.45)',
        actual: accentColor.value ? `rgba(${accentColor.value}, 0.8)` : '#5B84E0',
        baseline: tertiaryColor.value || '#888',
        label: labelColor.value,
        splitLine: splitLineColor.value,
        currentWeek: accentColor.value
            ? `rgba(${accentColor.value}, 0.08)`
            : 'rgba(91,132,224,0.08)',
    })
);
</script>

<template>
    <Card>
        <div class="px-4 pt-3 pb-2" data-testid="tracking_chart">
            <h3 class="text-sm font-semibold text-text-primary">Planned vs actual, by week</h3>
            <v-chart v-if="weeks.length > 0" :autoresize="true" class="chart" :option="option" />
            <p v-else class="py-6 text-sm text-text-secondary">No weeks to show yet.</p>
        </div>
    </Card>
</template>

<style scoped>
.chart {
    height: 240px;
    background: transparent;
}
</style>
