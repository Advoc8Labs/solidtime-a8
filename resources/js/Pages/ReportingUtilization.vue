<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { ChartBarIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import ReportingTabNavbar from '@/Components/Common/Reporting/ReportingTabNavbar.vue';
import ReportingKpiCard from '@/Components/Common/Reporting/ReportingKpiCard.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import { Button } from '@/packages/ui/src/Buttons';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import ShowMoneyToggle from '@/Components/Common/Resourcing/ShowMoneyToggle.vue';
import UtilizationTable from '@/Components/Common/Resourcing/UtilizationTable.vue';
import UtilizationSidePanel from '@/Components/Common/Resourcing/UtilizationSidePanel.vue';
import { useShowMoneySetting } from '@/Components/Common/Resourcing/useShowMoney';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';
import { departmentsOf } from '@/Components/Common/Resourcing/teamView';
import {
    AMBER_POINTS,
    BENCH_POINTS,
    TONE_TEXT_CLASS,
    UTILIZATION_COLOUR_NOTE,
    UTILIZATION_DEFINITION,
    addMonths,
    buildUtilizationQuery,
    defaultKpiMonth,
    defaultMonthRange,
    formatPercent,
    formatUtilizationHours,
    hasAnyCapacity,
    hasAnyTarget,
    monthLabel,
    monthOf,
    monthsBetween,
    normalizeMonthRange,
    pageMonthRange,
    utilizationKpis,
    type MonthRange,
    type UtilizationFilters,
} from '@/Components/Common/Resourcing/utilizationReport';
import { useUtilizationReportQuery } from '@/utils/useUtilization';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { formatCents } from '@/packages/ui/src/utils/money';
import { getOrganizationCurrencyString } from '@/utils/money';
import {
    canUpdateOrganization,
    canViewAllUtilization,
    canViewMembers,
    canViewOwnUtilization,
    canViewResourcingCosts,
} from '@/utils/permissions';
import type { MemberEmploymentType, UtilizationPerson } from '@/packages/api/src';

const ALL = 'all';

const canViewAll = canViewAllUtilization();
const canViewOwn = canViewOwnUtilization();
// Employees with only `utilization:view:own` get the page with just their own row.
const ownMemberId = !canViewAll && canViewOwn ? (getCurrentMembershipId() ?? null) : null;
const canSeeReport = canViewAll || ownMemberId !== null;
const canSeeCosts = canViewResourcingCosts();

const currentMonth = monthOf(new Date());
const range = ref<MonthRange>(defaultMonthRange(currentMonth));

// The months offered in the range pickers: two years back, one year ahead (and the selected ones)
const monthOptions = computed(() => {
    const options = new Set(
        monthsBetween(addMonths(currentMonth, -24), addMonths(currentMonth, 12))
    );
    options.add(range.value.from);
    options.add(range.value.to);
    return [...options].sort();
});
const fromValue = computed({
    get: () => range.value.from,
    set: (value: string) => {
        range.value = normalizeMonthRange(value, range.value.to < value ? value : range.value.to);
    },
});
const toValue = computed({
    get: () => range.value.to,
    set: (value: string) => {
        range.value = normalizeMonthRange(
            value < range.value.from ? value : range.value.from,
            value
        );
    },
});
function page(direction: 1 | -1) {
    range.value = pageMonthRange(range.value, direction);
}
function resetRange() {
    range.value = defaultMonthRange(currentMonth);
}
const isDefaultRange = computed(() => {
    const defaults = defaultMonthRange(currentMonth);
    return range.value.from === defaults.from && range.value.to === defaults.to;
});

const filters = reactive<UtilizationFilters>({
    department: null,
    type: null,
    placeholders: true,
});
const typeValue = computed({
    get: () => filters.type ?? ALL,
    set: (value: string) => {
        filters.type = value === ALL ? null : (value as MemberEmploymentType);
    },
});
const departmentValue = computed({
    get: () => filters.department ?? ALL,
    set: (value: string) => {
        filters.department = value === ALL ? null : value;
    },
});

const reportQuery = computed(() => buildUtilizationQuery(range.value, filters, ownMemberId));
const { report, isLoading, isFetching, isError } = useUtilizationReportQuery(
    reportQuery,
    canSeeReport
);

const { members } = useMembersQuery({ enabled: () => canViewAll && canViewMembers() });
const departments = computed(() =>
    departmentsOf([...members.value, ...(report.value?.people ?? [])])
);

const visibleMonths = computed(
    () => report.value?.months ?? monthsBetween(range.value.from, range.value.to)
);

// KPI row: the current month by default, any month of the range on request
const pickedKpiMonth = ref<string | null>(null);
const kpiMonth = computed(() => {
    const months = report.value?.months ?? [];
    if (pickedKpiMonth.value !== null && months.includes(pickedKpiMonth.value)) {
        return pickedKpiMonth.value;
    }
    return defaultKpiMonth(months, report.value?.current_month ?? currentMonth);
});
const kpiMonthValue = computed({
    get: () => kpiMonth.value ?? '',
    set: (value: string) => {
        pickedKpiMonth.value = value;
    },
});
// Money and the amber band of the organization
const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const amberPoints = computed(() => organization.value?.utilization_amber_points ?? AMBER_POINTS);

const kpis = computed(() =>
    report.value && kpiMonth.value
        ? utilizationKpis(report.value, kpiMonth.value, amberPoints.value)
        : null
);

const showMoneySetting = useShowMoneySetting();
const kpiMoney = computed(() =>
    report.value && kpiMonth.value ? (report.value.totals[kpiMonth.value]?.money ?? null) : null
);
const hasMoney = computed(() => canSeeCosts && kpiMoney.value !== null);
const showMoney = computed(() => hasMoney.value && showMoneySetting.value);

function formatMoney(cents: number): string {
    return (
        formatCents(
            cents,
            getOrganizationCurrencyString(),
            organization.value?.currency_format,
            organization.value?.currency_symbol,
            organization.value?.number_format
        ) ?? ''
    );
}
function moneyText(cents: number | null | undefined): string {
    return cents === null || cents === undefined ? '–' : formatMoney(cents);
}

// Empty states
const people = computed(() => report.value?.people ?? []);
const noTargets = computed(() => people.value.length > 0 && !hasAnyTarget(people.value));
const noCapacity = computed(() => people.value.length > 0 && !hasAnyCapacity(people.value));
const teamsSettingsUrl = computed(() => {
    const organizationId = getCurrentOrganizationId();
    try {
        return organizationId ? route('organizations.show', organizationId) : null;
    } catch {
        return null;
    }
});

// Side panel
const selected = ref<{ memberId: string; month: string } | null>(null);
const panelOpen = ref(false);
function openCell(person: UtilizationPerson, month: string) {
    selected.value = { memberId: person.member_id, month };
    panelOpen.value = true;
}
const highlighted = computed(() => (panelOpen.value ? selected.value : null));

// A8: definitions of the key figures
const TEAM_UTILIZATION_INFO = `${UTILIZATION_DEFINITION} ${UTILIZATION_COLOUR_NOTE}`;
const UNDER_TARGET_INFO =
    'People whose utilization this month is below their own target, by any amount.';
const INTERNAL_HOURS_INFO =
    'Time on internal projects or tasks, or with no project. Non-billable client work is not included.';
const benchInfo = computed(() =>
    kpis.value
        ? `People whose firm billable plan for ${monthLabel(kpis.value.nextMonth)} is more than ${BENCH_POINTS} points under their target.`
        : ''
);
const PLACEHOLDERS_INFO =
    'Include placeholder people (unfilled roles you plan with) in the list and totals.';
</script>

<template>
    <AppLayout title="Utilization" data-testid="utilization_view">
        <MainContainer
            class="h-14 sm:h-16 border-b border-default-background-separator flex flex-wrap gap-y-3 justify-between items-center">
            <div class="flex items-center space-x-3 sm:space-x-6">
                <PageTitle :icon="ChartBarIcon" title="Reporting"></PageTitle>
                <ReportingTabNavbar
                    active="utilization"
                    class="hidden sm:flex"></ReportingTabNavbar>
            </div>
        </MainContainer>
        <MainContainer class="sm:hidden py-2 border-b border-default-background-separator">
            <ReportingTabNavbar active="utilization"></ReportingTabNavbar>
        </MainContainer>

        <MainContainer v-if="!canSeeReport" class="py-10">
            <p class="text-sm text-text-secondary">
                You do not have access to the utilization report.
            </p>
        </MainContainer>

        <MainContainer v-else class="py-4 space-y-4">
            <!-- Header: range and filters -->
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <div class="flex items-center gap-2">
                    <span class="text-text-secondary">From</span>
                    <Select v-model="fromValue">
                        <SelectTrigger size="sm" class="w-32" aria-label="From month">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem v-for="month in monthOptions" :key="month" :value="month">
                                {{ monthLabel(month) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <span class="text-text-secondary">to</span>
                    <Select v-model="toValue">
                        <SelectTrigger size="sm" class="w-32" aria-label="To month">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem v-for="month in monthOptions" :key="month" :value="month">
                                {{ monthLabel(month) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Previous months"
                        @click="page(-1)">
                        <ChevronLeft class="size-4" />
                    </Button>
                    <Button variant="ghost" size="icon" aria-label="Next months" @click="page(1)">
                        <ChevronRight class="size-4" />
                    </Button>
                    <Button v-if="!isDefaultRange" variant="ghost" size="sm" @click="resetRange">
                        Today
                    </Button>
                </div>
                <template v-if="canViewAll">
                    <Select v-model="departmentValue">
                        <SelectTrigger size="sm" class="w-44" aria-label="Department">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ALL">All departments</SelectItem>
                            <SelectItem
                                v-for="department in departments"
                                :key="department"
                                :value="department">
                                {{ department }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <Select v-model="typeValue">
                        <SelectTrigger size="sm" class="w-36" aria-label="Type">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ALL">All types</SelectItem>
                            <SelectItem
                                v-for="option in employmentTypeOptions"
                                :key="option.value"
                                :value="option.value">
                                {{ option.label }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <span class="flex items-center gap-1">
                        <label class="flex items-center gap-2 text-text-primary">
                            <input
                                v-model="filters.placeholders"
                                type="checkbox"
                                name="utilizationFilterPlaceholders"
                                class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                            Placeholders
                        </label>
                        <InfoTip label="Placeholders" :text="PLACEHOLDERS_INFO" />
                    </span>
                </template>
                <LoadingSpinner v-if="isFetching" class="size-4" />
                <span class="flex-1"></span>
                <ShowMoneyToggle
                    v-if="hasMoney"
                    v-model="showMoneySetting"
                    test-id="utilization_show_money" />
            </div>

            <p v-if="isError && !report" class="py-6 text-sm text-text-secondary">
                The utilization report could not be loaded.
            </p>

            <!-- Empty states -->
            <div
                v-if="noTargets"
                class="rounded-lg border border-card-border bg-card-background px-4 py-3 text-sm text-text-secondary"
                data-testid="utilization_no_targets">
                No utilization targets are set yet, so cells are not coloured.
                <template v-if="canUpdateOrganization() && teamsSettingsUrl">
                    Set default targets by job title, department or type in the
                    <a :href="teamsSettingsUrl" class="text-text-primary underline"
                        >Teams settings</a
                    >, or a personal target on a member.
                </template>
                <template v-else>Ask an admin to set utilization targets.</template>
            </div>
            <div
                v-if="noCapacity"
                class="rounded-lg border border-card-border bg-card-background px-4 py-3 text-sm text-text-secondary"
                data-testid="utilization_no_capacity">
                Nobody has capacity in these months, so utilization cannot be calculated. Check the
                weekly capacity, working days and availability on the Members page.
            </div>

            <!-- KPI row -->
            <section v-if="kpis" class="space-y-2" data-testid="utilization_kpis">
                <div class="flex items-center gap-2 text-sm">
                    <span class="font-semibold text-text-primary">Key figures for</span>
                    <Select v-model="kpiMonthValue">
                        <SelectTrigger size="sm" class="w-32" aria-label="Key figures month">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="month in report?.months ?? []"
                                :key="month"
                                :value="month">
                                {{ monthLabel(month) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <span v-if="kpis.phase === 'future'" class="text-xs text-text-tertiary"
                        >planned</span
                    >
                    <span v-else-if="kpis.phase === 'current'" class="text-xs text-text-tertiary"
                        >to date</span
                    >
                </div>
                <dl class="grid grid-cols-2 lg:grid-cols-5 gap-3">
                    <ReportingKpiCard
                        :title="canViewAll ? 'Team utilization' : 'My utilization'"
                        :info="TEAM_UTILIZATION_INFO"
                        data-testid="utilization_kpi_team">
                        <span class="tabular-nums" :class="TONE_TEXT_CLASS[kpis.tone]">{{
                            formatPercent(kpis.utilization)
                        }}</span>
                        <span
                            v-if="kpis.phase === 'current'"
                            class="pl-1 text-sm font-normal text-text-secondary"
                            >to date</span
                        >
                        <span
                            v-if="kpis.fullMonthUtilization !== null"
                            class="block text-xs font-normal pt-0.5 text-text-secondary"
                            data-testid="utilization_kpi_full_month"
                            >{{ formatPercent(kpis.fullMonthUtilization) }} of full month</span
                        >
                        <span class="block text-xs font-normal pt-0.5 text-text-tertiary">
                            <template v-if="kpis.blendedTarget !== null"
                                >target {{ kpis.blendedTarget }}%</template
                            >
                            <template v-else>no target</template>
                            <template v-if="kpis.plannedUtilization !== null">
                                · plan {{ kpis.plannedUtilization }}%</template
                            >
                        </span>
                    </ReportingKpiCard>
                    <ReportingKpiCard
                        :title="kpis.phase === 'future' ? 'Planned billable' : 'Billable hours'">
                        <span class="tabular-nums">{{
                            formatUtilizationHours(kpis.billableSeconds)
                        }}</span>
                    </ReportingKpiCard>
                    <ReportingKpiCard
                        :title="kpis.phase === 'future' ? 'Planned internal' : 'Internal hours'"
                        :info="INTERNAL_HOURS_INFO">
                        <span class="tabular-nums">{{
                            formatUtilizationHours(kpis.internalSeconds)
                        }}</span>
                    </ReportingKpiCard>
                    <ReportingKpiCard
                        title="Under target"
                        :info="UNDER_TARGET_INFO"
                        data-testid="utilization_kpi_under_target">
                        <span class="tabular-nums">{{ kpis.peopleUnderTarget }}</span>
                        <span class="block text-xs font-normal pt-0.5 text-text-tertiary"
                            >of {{ kpis.peopleWithTarget }} with a target</span
                        >
                    </ReportingKpiCard>
                    <ReportingKpiCard title="Bench next month" :info="benchInfo">
                        <span class="tabular-nums">{{
                            kpis.benchNextMonth === null ? '–' : kpis.benchNextMonth
                        }}</span>
                        <span class="block text-xs font-normal pt-0.5 text-text-tertiary"
                            >{{ monthLabel(kpis.nextMonth) }}, planned under target</span
                        >
                    </ReportingKpiCard>
                </dl>
                <dl
                    v-if="showMoney && kpiMoney"
                    class="grid grid-cols-2 lg:grid-cols-3 gap-3"
                    data-testid="utilization_money_kpis">
                    <ReportingKpiCard
                        title="Revenue"
                        info="Billable hours × the billable rate of each time entry.">
                        <span class="tabular-nums">{{ moneyText(kpiMoney.revenue) }}</span>
                    </ReportingKpiCard>
                    <ReportingKpiCard title="Cost" info="All tracked hours × cost rate.">
                        <span class="tabular-nums">{{ moneyText(kpiMoney.cost) }}</span>
                    </ReportingKpiCard>
                    <ReportingKpiCard title="Margin" info="Revenue minus cost.">
                        <span class="tabular-nums">{{ moneyText(kpiMoney.margin) }}</span>
                    </ReportingKpiCard>
                </dl>
            </section>

            <!-- Main table -->
            <UtilizationTable
                :report="report"
                :months="visibleMonths"
                :loading="isLoading"
                :selected="highlighted"
                :amber-points="amberPoints"
                @select="openCell" />

            <div class="text-xs text-text-tertiary flex flex-wrap gap-x-3 gap-y-1">
                <span class="flex items-center gap-1"
                    >Billable utilization against target
                    <InfoTip label="Utilization colours" :text="TEAM_UTILIZATION_INFO" />:</span
                >
                <span
                    ><span class="inline-block size-2.5 rounded-sm bg-green-500/40"></span> at or
                    above target</span
                >
                <span
                    ><span class="inline-block size-2.5 rounded-sm bg-amber-500/40"></span> up to
                    {{ amberPoints }} points under</span
                >
                <span
                    ><span class="inline-block size-2.5 rounded-sm bg-red-500/40"></span> further
                    under</span
                >
                <span><em>italic</em>: planned (future months)</span>
                <span class="text-purple-600 dark:text-purple-300"
                    >+x h tent.: tentative, not counted</span
                >
            </div>
        </MainContainer>

        <UtilizationSidePanel
            v-model:open="panelOpen"
            :member-id="selected?.memberId ?? null"
            :month="selected?.month ?? null"
            :show-money="showMoney"
            :format-money="formatMoney"
            :amber-points="amberPoints" />
    </AppLayout>
</template>
