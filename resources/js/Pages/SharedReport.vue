<script setup lang="ts">
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import { ChartBarIcon } from '@heroicons/vue/20/solid';
import ReportingChart from '@/Components/Common/Reporting/ReportingChart.vue';
import { formatReportingDuration } from '@/packages/ui/src/utils/time';
import ReportingRow from '@/Components/Common/Reporting/ReportingRow.vue';
import ReportingPieChart from '@/Components/Common/Reporting/ReportingPieChart.vue';
import { formatCents } from '@/packages/ui/src/utils/money';
import type { CurrencyFormat } from '@/packages/ui/src/utils/money';
import { computed, onMounted, provide, ref } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { api } from '@/packages/api/src';
import { getRandomColorWithSeed } from '@/packages/ui/src/utils/color';
import { useReportingStore } from '@/utils/useReporting';
import { Head } from '@inertiajs/vue3';
import { useTheme } from '@/utils/theme';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import type { DateFormat } from '@/packages/ui/src/utils/time';
import {
    SHARED_REPORT_EMPTY,
    SHARED_REPORT_UNAVAILABLE,
    sharedReportDateRange,
    sharedReportFilterSummary,
} from '@/Components/Common/Report/sharedReportSummary';
import { BILLABLE_AMOUNT_INFO } from '@/Components/Common/Reporting/reportingCopy';

const sharedSecret = ref<string | null>(null);

const hasSharedSecret = computed(() => {
    return sharedSecret.value !== null;
});

const secretChecked = ref(false);

const { data: sharedReportResponseData, isError: sharedReportFailed } = useQuery({
    enabled: hasSharedSecret,
    retry: false,
    queryKey: ['reporting', sharedSecret],
    queryFn: () =>
        api.getPublicReport({
            headers: {
                'X-Api-Key': sharedSecret.value,
            },
        }),
});

onMounted(() => {
    const currentUrl = window.location.href;
    // check if # exists exactly once in the URL
    if (currentUrl.split('#').length === 2) {
        sharedSecret.value = currentUrl.split('#')[1] || null;
    }
    secretChecked.value = true;
});

// A8: a missing, wrong, expired or turned-off link all answer 404; say so instead of
// showing an empty report.
const reportUnavailable = computed(
    () => sharedReportFailed.value || (secretChecked.value && !hasSharedSecret.value)
);

const reportDateRange = computed(() => {
    const report = sharedReportResponseData.value;
    if (!report) {
        return null;
    }
    return sharedReportDateRange(
        report.properties.start,
        report.properties.end,
        report.properties.timezone,
        report.date_format as DateFormat
    );
});

const reportFilters = computed(() =>
    sharedReportFilterSummary(sharedReportResponseData.value?.properties.filters)
);

const reportCurrency = computed(() => {
    if (sharedReportResponseData.value) {
        return sharedReportResponseData.value?.currency;
    }
    return 'EUR';
});

const reportIntervalFormat = computed(() => {
    return sharedReportResponseData.value?.interval_format;
});

const reportNumberFormat = computed(() => {
    return sharedReportResponseData.value?.number_format;
});

const reportCurrencyFormat = computed(() => {
    return (sharedReportResponseData.value?.currency_format ?? 'symbol-before') as CurrencyFormat;
});

const reportDateFormat = computed(() => {
    return sharedReportResponseData.value?.date_format;
});

const reportCurrencySymbol = computed(() => {
    return sharedReportResponseData.value?.currency_symbol;
});

provide(
    'organization',
    computed(() => ({
        'number_format': reportNumberFormat.value,
        'interval_format': reportIntervalFormat.value,
        'currency_format': reportCurrencyFormat.value,
        'currency_symbol': reportCurrencySymbol.value,
        'date_format': reportDateFormat.value,
    }))
);

const aggregatedTableTimeEntries = computed(() => {
    if (sharedReportResponseData.value) {
        return sharedReportResponseData.value?.data;
    }
    return {
        grouped_data: [],
        grouped_type: 'project',
        seconds: 0,
        cost: 0,
    };
});
const aggregatedGraphTimeEntries = computed(() => {
    if (sharedReportResponseData.value) {
        return sharedReportResponseData.value?.history_data;
    }
    // Placeholder Data
    return {
        grouped_data: [],
        grouped_type: 'project',
        seconds: 0,
        cost: 0,
    };
});

const group = computed(() => {
    if (sharedReportResponseData.value) {
        return sharedReportResponseData.value?.properties.group;
    }
    return 'billable';
});

const subGroup = computed(() => {
    if (sharedReportResponseData.value) {
        return sharedReportResponseData.value?.properties.sub_group;
    }
    return 'project';
});
const { emptyPlaceholder, getNameForReportingRowEntry } = useReportingStore();

/**
 * The public report endpoint has no descriptor for time group types, so their labels are
 * derived from the raw group key.
 */
function resolveLabel(
    description: string | null | undefined,
    key: string | null | undefined,
    groupedType: string
) {
    if (description !== null && description !== undefined) {
        return description;
    }
    return (
        getNameForReportingRowEntry(key ?? null, groupedType, reportDateFormat.value) ??
        emptyPlaceholder[groupedType] ??
        ''
    );
}

const groupedPieChartData = computed(() => {
    return (
        aggregatedTableTimeEntries.value?.grouped_data?.map((entry) => {
            const groupedType = aggregatedTableTimeEntries.value?.grouped_type ?? 'project';
            const name = resolveLabel(entry.description, entry.key, groupedType);
            if (name === emptyPlaceholder[groupedType]) {
                return {
                    value: entry.seconds,
                    name: name,
                    color: '#CCCCCC',
                };
            }
            return {
                value: entry.seconds,
                name: name,
                color: entry.color ?? getRandomColorWithSeed(name),
            };
        }) ?? []
    );
});

const tableData = computed(() => {
    return aggregatedTableTimeEntries.value?.grouped_data?.map((entry) => {
        return {
            key: entry.key,
            seconds: entry.seconds,
            cost: entry.cost,
            description: resolveLabel(
                entry.description,
                entry.key,
                aggregatedTableTimeEntries.value?.grouped_type ?? 'project'
            ),
            grouped_data:
                entry.grouped_data?.map((el) => {
                    return {
                        key: el.key,
                        seconds: el.seconds,
                        cost: el.cost,
                        description: resolveLabel(
                            el.description,
                            el.key,
                            entry.grouped_type ?? 'project'
                        ),
                    };
                }) ?? [],
        };
    });
});

const { groupByOptions } = useReportingStore();

function getGroupLabel(key: string) {
    return groupByOptions.find((option) => {
        return option.value === key;
    })?.label;
}

onMounted(async () => {
    useTheme();
});
</script>

<template>
    <Head :title="sharedReportResponseData?.name" />

    <div class="text-text-secondary">
        <MainContainer
            data-testid="shared_report_header"
            class="py-3 sm:py-5 border-b border-default-background-separator flex flex-col gap-1">
            <!-- A8: say which report this is, what period and which filters it covers -->
            <PageTitle
                :icon="ChartBarIcon"
                :title="sharedReportResponseData?.name ?? 'Shared report'"></PageTitle>
            <p
                v-if="sharedReportResponseData?.description"
                class="text-sm text-text-primary"
                data-testid="shared_report_description">
                {{ sharedReportResponseData.description }}
            </p>
            <div
                v-if="reportDateRange"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-text-secondary">
                <span data-testid="shared_report_date_range">{{ reportDateRange }}</span>
                <span v-if="reportFilters.length > 0" data-testid="shared_report_filters">
                    Filtered by: {{ reportFilters.join(' · ') }}
                </span>
            </div>
        </MainContainer>
        <MainContainer v-if="reportUnavailable">
            <div
                class="flex flex-col items-center justify-center py-16 text-center"
                data-testid="shared_report_unavailable"
                role="alert">
                <p class="text-lg text-text-primary font-semibold">Report not available</p>
                <p>{{ SHARED_REPORT_UNAVAILABLE }}</p>
            </div>
        </MainContainer>
        <template v-else>
            <MainContainer>
                <div class="pt-10 w-full px-3 relative">
                    <ReportingChart
                        :empty-hint="SHARED_REPORT_EMPTY"
                        :grouped-type="aggregatedGraphTimeEntries?.grouped_type"
                        :grouped-data="aggregatedGraphTimeEntries?.grouped_data"></ReportingChart>
                </div>
            </MainContainer>
            <MainContainer>
                <div class="sm:grid grid-cols-4 pt-6 items-start">
                    <div
                        class="col-span-3 bg-card-background rounded-lg border border-card-border pt-3">
                        <div
                            class="text-sm flex text-text-primary items-center font-medium px-6 border-b border-card-background-separator pb-3">
                            Group by
                            <strong class="px-2">{{ getGroupLabel(group) }}</strong>
                            and
                            <strong class="px-2">{{ getGroupLabel(subGroup) }}</strong>
                        </div>
                        <div
                            class="grid items-center"
                            style="grid-template-columns: 1fr 100px 150px">
                            <div
                                class="contents [&>*]:border-card-background-separator [&>*]:border-b [&>*]:bg-tertiary [&>*]:pb-1.5 [&>*]:pt-1 text-text-secondary text-sm">
                                <div class="pl-6">Name</div>
                                <div class="text-right">Duration</div>
                                <div class="flex items-center justify-end gap-1 pr-6">
                                    Billable amount
                                    <InfoTip label="Billable amount" :text="BILLABLE_AMOUNT_INFO" />
                                </div>
                            </div>
                            <template
                                v-if="
                                    aggregatedTableTimeEntries?.grouped_data &&
                                    aggregatedTableTimeEntries.grouped_data?.length > 0
                                ">
                                <ReportingRow
                                    v-for="entry in tableData"
                                    :key="entry.key ?? 'none'"
                                    :currency="reportCurrency"
                                    :currency-format="reportCurrencyFormat"
                                    :show-cost="true"
                                    :entry="entry"></ReportingRow>
                                <div
                                    class="contents [&>*]:transition text-text-tertiary [&>*]:h-[50px]">
                                    <div class="flex items-center pl-6 font-medium">
                                        <span>Total</span>
                                    </div>
                                    <div class="justify-end flex items-center font-medium">
                                        {{
                                            formatReportingDuration(
                                                aggregatedTableTimeEntries.seconds,
                                                reportIntervalFormat,
                                                reportNumberFormat
                                            )
                                        }}
                                    </div>
                                    <div class="justify-end pr-6 flex items-center font-medium">
                                        {{
                                            aggregatedTableTimeEntries.cost
                                                ? formatCents(
                                                      aggregatedTableTimeEntries.cost,
                                                      reportCurrency,
                                                      reportCurrencyFormat,
                                                      reportCurrencySymbol,
                                                      reportNumberFormat
                                                  )
                                                : '--'
                                        }}
                                    </div>
                                </div>
                            </template>
                            <div
                                v-else
                                class="chart flex flex-col items-center justify-center py-12 col-span-3">
                                <p class="text-lg text-text-primary font-semibold">
                                    No time entries found
                                </p>
                                <p>{{ SHARED_REPORT_EMPTY }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="px-2 lg:px-4">
                        <ReportingPieChart :data="groupedPieChartData"></ReportingPieChart>
                    </div>
                </div>
            </MainContainer>
        </template>
    </div>
</template>
