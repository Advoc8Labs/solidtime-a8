<script setup lang="ts">
import VChart, { THEME_KEY } from 'vue-echarts';
import { computed, provide, inject, shallowRef, type ComputedRef } from 'vue';
import LinearGradient from 'zrender/lib/graphic/LinearGradient';
import { formatDate, formatReportingDuration, formatWeek } from '@/packages/ui/src/utils/time';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { BarChart } from 'echarts/charts';
import {
    GridComponent,
    LegendComponent,
    TitleComponent,
    TooltipComponent,
} from 'echarts/components';
import type { AggregatedTimeEntries, Organization } from '@/packages/api/src';
import { useCssVariable } from '@/packages/ui/src';
import {
    axisHoursLabel,
    chartAriaLabel,
    chartSummaryRows,
} from '@/Components/Common/Reporting/reportingChartText';

use([CanvasRenderer, BarChart, TitleComponent, GridComponent, TooltipComponent, LegendComponent]);

provide(THEME_KEY, 'dark');

const organization = inject<ComputedRef<Organization>>('organization');
const chart = shallowRef(null);
type GroupedData = AggregatedTimeEntries['grouped_data'];

const props = withDefaults(
    defineProps<{
        groupedData: GroupedData;
        groupedType: string | null;
        /** Second line of the empty state; the public shared report has no filters to change. */
        emptyHint?: string;
    }>(),
    { emptyHint: 'Try to change the filters and time range' }
);

function formatDurationValue(value: number): string {
    return formatReportingDuration(
        value,
        organization?.value?.interval_format,
        organization?.value?.number_format
    );
}

// A8: the chart is a canvas; its accessible name carries the figures.
const chartLabel = computed(() =>
    chartAriaLabel(
        props.groupedType === 'week' ? 'Tracked time per week' : 'Tracked time per date',
        chartSummaryRows(
            xAxisLabels.value ?? [],
            props.groupedData?.map((el) => el.seconds) ?? [],
            formatDurationValue
        )
    )
);

const xAxisLabels = computed(() => {
    if (props.groupedType === 'week') {
        return props?.groupedData?.map((el) => formatWeek(el.key));
    }
    return props?.groupedData?.map((el) =>
        formatDate(el.key ?? '', organization?.value?.date_format)
    );
});
const accentColor = useCssVariable('--theme-color-chart');
const labelColor = useCssVariable('--color-text-secondary');
const markLineColor = useCssVariable('--color-border-secondary');
const splitLineColor = useCssVariable('--color-border-tertiary');

const seriesData = computed(() => {
    return props?.groupedData?.map((el) => {
        return {
            value: el.seconds,
            ...{
                itemStyle: {
                    borderColor: new LinearGradient(0, 0, 0, 1, [
                        {
                            offset: 0,
                            color: 'rgba(' + accentColor.value + ',0.7)',
                        },
                        {
                            offset: 1,
                            color: 'rgba(' + accentColor.value + ',0.5)',
                        },
                    ]),
                    emphasis: {
                        color: new LinearGradient(0, 0, 0, 1, [
                            {
                                offset: 0,
                                color: 'rgba(' + accentColor.value + ',0.9)',
                            },
                            {
                                offset: 1,
                                color: 'rgba(' + accentColor.value + ',0.7)',
                            },
                        ]),
                    },
                    borderRadius: [12, 12, 0, 0],
                    color: new LinearGradient(0, 0, 0, 1, [
                        {
                            offset: 0,
                            color: 'rgba(' + accentColor.value + ',0.7)',
                        },
                        {
                            offset: 1,
                            color: 'rgba(' + accentColor.value + ',0.5)',
                        },
                    ]),
                },
            },
        };
    });
});

const option = computed(() => ({
    tooltip: {
        trigger: 'item',
    },
    grid: {
        top: 8,
        right: 0,
        bottom: 50,
        left: 0,
        containLabel: true,
    },
    backgroundColor: 'transparent',
    xAxis: {
        type: 'category',
        data: xAxisLabels.value,
        markLine: {
            lineStyle: {
                color: markLineColor.value,
                type: 'dashed',
            },
        },
        axisLine: {
            show: false,
        },
        axisLabel: {
            fontSize: 12,
            fontWeight: 400,
            color: labelColor.value,
            margin: 16,
            fontFamily: 'Inter, sans-serif',
        },
        axisTick: {
            show: false,
        },
    },
    yAxis: {
        type: 'value',
        // A8: hour values on the axis, so bar heights can be read
        axisLabel: {
            show: true,
            fontSize: 11,
            color: labelColor.value,
            fontFamily: 'Inter, sans-serif',
            formatter: (value: number) => axisHoursLabel(value),
        },
        splitLine: {
            lineStyle: {
                color: splitLineColor.value,
            },
        },
    },
    series: [
        {
            data: seriesData.value,
            type: 'bar',
            tooltip: {
                valueFormatter: (value: number) => formatDurationValue(value),
            },
        },
    ],
}));
</script>

<template>
    <div class="w-[calc(100%-1px)]">
        <div
            v-if="groupedData && groupedData?.length > 0"
            role="img"
            data-testid="reporting_chart"
            :aria-label="chartLabel">
            <v-chart ref="chart" :autoresize="true" class="chart" :option="option" />
        </div>
        <div v-else class="chart flex flex-col items-center justify-center">
            <p class="text-lg text-text-primary font-semibold">No time entries found</p>
            <p>{{ emptyHint }}</p>
        </div>
    </div>
</template>

<style scoped>
.chart {
    height: 300px;
    background: transparent;
}
</style>
