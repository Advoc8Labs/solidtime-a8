<script setup lang="ts">
import VChart, { THEME_KEY } from 'vue-echarts';
import { computed, provide, inject, type ComputedRef } from 'vue';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { PieChart } from 'echarts/charts';
import {
    GridComponent,
    LegendComponent,
    TitleComponent,
    TooltipComponent,
} from 'echarts/components';
import { formatReportingDuration } from '@/packages/ui/src/utils/time';
import { useCssVariable } from '@/packages/ui/src';
import type { Organization } from '@/packages/api/src';
import {
    chartAriaLabel,
    pieTooltipText,
    shareOfTotal,
} from '@/Components/Common/Reporting/reportingChartText';

use([CanvasRenderer, PieChart, TitleComponent, GridComponent, TooltipComponent, LegendComponent]);

provide(THEME_KEY, 'dark');

const organization = inject<ComputedRef<Organization>>('organization');

type ReportingChartDataEntry = {
    value: number;
    name: string;
    color: string;
}[];

const props = defineProps<{
    data: ReportingChartDataEntry | null;
}>();
const labelColor = useCssVariable('--color-text-secondary');

function formatDurationValue(value: number): string {
    return formatReportingDuration(
        value,
        organization?.value?.interval_format,
        organization?.value?.number_format
    );
}

// A8: the chart is a canvas; its accessible name carries the figures.
const chartLabel = computed(() => {
    const total = props.data?.reduce((sum, el) => sum + el.value, 0) ?? 0;
    return chartAriaLabel(
        'Tracked time by group',
        (props.data ?? []).map((el) => ({
            label: el.name,
            value: formatDurationValue(el.value),
            share: shareOfTotal(el.value, total),
        }))
    );
});

const seriesData = computed(() => {
    return props.data?.map((el) => {
        return {
            ...el,
            ...{
                itemStyle: {
                    color: `${el.color}BB`,
                },
                emphasis: {
                    itemStyle: {
                        color: `${el.color}`,
                    },
                },
            },
        };
    });
});
const option = computed(() => ({
    tooltip: {
        trigger: 'item',
    },
    legend: {
        show: true,
        top: '250px',
        textStyle: {
            color: labelColor.value,
        },
    },
    backgroundColor: 'transparent',
    series: [
        {
            label: {
                show: false,
            },
            // A8: duration and share of the total ({d}%) in the tooltip
            tooltip: {
                formatter: (params: { name: string; value: number; percent?: number }) =>
                    pieTooltipText(params.name, formatDurationValue(params.value), params.percent),
            },
            data: seriesData.value,
            radius: ['30%', '60%'],
            top: '-45%',
            type: 'pie',
        },
    ],
}));
</script>

<template>
    <div role="img" data-testid="reporting_pie_chart" :aria-label="chartLabel">
        <v-chart
            class="background-transparent max-w-[300px] mx-auto h-[460px]"
            :autoresize="true"
            :option="option" />
    </div>
</template>

<style scoped></style>
