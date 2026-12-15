<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ChartBarIcon } from '@heroicons/vue/20/solid';
import { Flag } from '@lucide/vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import ReportingTabNavbar from '@/Components/Common/Reporting/ReportingTabNavbar.vue';
import StatCard from '@/Components/Common/StatCard.vue';
import ReportingKpiCard from '@/Components/Common/Reporting/ReportingKpiCard.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import ShowMoneyToggle from '@/Components/Common/Resourcing/ShowMoneyToggle.vue';
import { useShowMoneySetting } from '@/Components/Common/Resourcing/useShowMoney';
import {
    VARIANCE_STATUS_CLASS,
    VARIANCE_STATUS_LABEL,
    buildPlanVsActualQuery,
    filterFlagged,
    formatHours,
    formatVariancePercent,
    groupByClient,
    thresholdText,
    type PlanVsActualFilters,
} from '@/Components/Common/Resourcing/planVsActual';
import { usePlanVsActualQuery } from '@/utils/usePlanVsActual';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatCents } from '@/packages/ui/src/utils/money';
import { getOrganizationCurrencyString } from '@/utils/money';
import { canViewPlanVsActual, canViewResourcingCosts } from '@/utils/permissions';
import type { PlanVsActualFigures } from '@/packages/api/src';

const ALL = 'all';

// A8: definitions shown in InfoTips (checked against PlanVsActualService / PlanVersionService)
const COMPARE_INFO =
    'Latest approved: the newest saved version of the plan (the approval or a later saved change). Baseline: the version saved at approval. Live: the plan as it is now, including unsaved edits. Projects without that version use the live plan.';
const VARIANCE_INFO = 'Tracked − planned; % of planned.';
const currencyCode = getOrganizationCurrencyString();
const canSeeReport = canViewPlanVsActual();
const canSeeCosts = canViewResourcingCosts();

const filters = reactive<PlanVsActualFilters>({
    compare: 'latest',
    from: null,
    to: null,
    clientIds: [],
    includeArchived: false,
    includeWithoutPlan: false,
});
const flaggedOnly = ref(false);
const view = ref<'projects' | 'clients'>('projects');

const clientValue = computed({
    get: () => filters.clientIds[0] ?? ALL,
    set: (value: string) => {
        filters.clientIds = value === ALL ? [] : [value];
    },
});
const fromValue = computed({
    get: () => filters.from ?? '',
    set: (value: string) => {
        filters.from = value === '' ? null : value;
    },
});
const toValue = computed({
    get: () => filters.to ?? '',
    set: (value: string) => {
        filters.to = value === '' ? null : value;
    },
});

const query = computed(() => buildPlanVsActualQuery(filters));
const { report, isLoading, isFetching, isError } = usePlanVsActualQuery(query, canSeeReport);
const { clients } = useClientsQuery();

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const showMoneySetting = useShowMoneySetting();
const hasMoney = computed(() => canSeeCosts && report.value?.totals.money !== undefined);
const showMoney = computed(() => hasMoney.value && showMoneySetting.value);
function money(cents: number | null | undefined): string {
    if (cents === null || cents === undefined) return '–';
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

const groups = computed(() =>
    report.value
        ? groupByClient(report.value.clients, report.value.projects)
              .map((group) => ({
                  ...group,
                  projects: filterFlagged(group.projects, flaggedOnly.value),
              }))
              .filter((group) => group.projects.length > 0)
        : []
);
const clientRows = computed(() => filterFlagged(report.value?.clients ?? [], flaggedOnly.value));
const flaggedCount = computed(
    () => report.value?.projects.filter((project) => project.flagged).length ?? 0
);

function varianceClass(figures: PlanVsActualFigures): string {
    if (!figures.flagged) return 'text-text-secondary';
    return figures.status === 'under' ? 'text-amber-600 dark:text-amber-400' : 'text-red-500';
}
function projectUrl(projectId: string): string | null {
    try {
        return route('projects.show', { project: projectId });
    } catch {
        return null;
    }
}
</script>

<template>
    <AppLayout title="Plan vs actual" data-testid="plan_vs_actual_view">
        <MainContainer
            class="h-14 sm:h-16 border-b border-default-background-separator flex flex-wrap gap-y-3 justify-between items-center">
            <div class="flex items-center space-x-3 sm:space-x-6">
                <PageTitle :icon="ChartBarIcon" title="Reporting"></PageTitle>
                <ReportingTabNavbar
                    active="plan-vs-actual"
                    class="hidden sm:flex"></ReportingTabNavbar>
            </div>
        </MainContainer>
        <!-- A8: the tabs on small screens -->
        <MainContainer class="sm:hidden py-2 border-b border-default-background-separator">
            <ReportingTabNavbar active="plan-vs-actual"></ReportingTabNavbar>
        </MainContainer>

        <MainContainer v-if="!canSeeReport" class="py-10">
            <p class="text-sm text-text-secondary">
                You do not have access to the plan vs actual report.
            </p>
        </MainContainer>

        <MainContainer v-else class="py-4 space-y-4">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <div class="flex items-center gap-1">
                    <Select v-model="filters.compare">
                        <SelectTrigger size="sm" class="w-44" aria-label="Compare with">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="latest">Latest approved plan</SelectItem>
                            <SelectItem value="baseline">Baseline</SelectItem>
                            <SelectItem value="live">Live plan</SelectItem>
                        </SelectContent>
                    </Select>
                    <InfoTip label="Compare with" :text="COMPARE_INFO" />
                </div>
                <label class="flex items-center gap-2 text-text-secondary">
                    From
                    <input
                        v-model="fromValue"
                        type="date"
                        name="planVsActualFrom"
                        class="h-8 rounded-md border border-input-border bg-transparent px-2 text-text-primary" />
                </label>
                <label class="flex items-center gap-2 text-text-secondary">
                    to
                    <input
                        v-model="toValue"
                        type="date"
                        name="planVsActualTo"
                        class="h-8 rounded-md border border-input-border bg-transparent px-2 text-text-primary" />
                </label>
                <Select v-model="clientValue">
                    <SelectTrigger size="sm" class="w-44" aria-label="Client">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ALL">All clients</SelectItem>
                        <SelectItem v-for="client in clients" :key="client.id" :value="client.id">
                            {{ client.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <label class="flex items-center gap-2 text-text-primary">
                    <input
                        v-model="flaggedOnly"
                        type="checkbox"
                        name="planVsActualFlagged"
                        class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                    Flagged only
                </label>
                <label class="flex items-center gap-2 text-text-primary">
                    <input
                        v-model="filters.includeWithoutPlan"
                        type="checkbox"
                        name="planVsActualWithoutPlan"
                        class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                    Projects without a plan
                </label>
                <label class="flex items-center gap-2 text-text-primary">
                    <input
                        v-model="filters.includeArchived"
                        type="checkbox"
                        name="planVsActualArchived"
                        class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                    Archived
                </label>
                <LoadingSpinner v-if="isFetching" class="size-4" />
                <span class="flex-1"></span>
                <ShowMoneyToggle
                    v-if="hasMoney"
                    v-model="showMoneySetting"
                    test-id="plan_vs_actual_show_money" />
            </div>

            <p v-if="isError && !report" class="py-6 text-sm text-text-secondary">
                The report could not be loaded.
            </p>

            <dl v-if="report" class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <StatCard title="Planned">
                    <span class="tabular-nums">{{
                        formatHours(report.totals.planned_seconds)
                    }}</span>
                    <span class="block text-xs font-normal pt-0.5 text-text-tertiary"
                        >of {{ formatHours(report.totals.planned_total_seconds) }} in the
                        plans</span
                    >
                </StatCard>
                <StatCard title="Tracked">
                    <span class="tabular-nums">{{
                        formatHours(report.totals.actual_seconds)
                    }}</span>
                </StatCard>
                <ReportingKpiCard title="Variance" :info="VARIANCE_INFO">
                    <span class="tabular-nums" :class="varianceClass(report.totals)">{{
                        formatVariancePercent(report.totals.variance_percent)
                    }}</span>
                    <span class="block text-xs font-normal pt-0.5 text-text-tertiary">{{
                        formatHours(report.totals.variance_seconds, true)
                    }}</span>
                </ReportingKpiCard>
                <StatCard title="Flagged projects">
                    <span class="tabular-nums">{{ flaggedCount }}</span>
                    <span class="block text-xs font-normal pt-0.5 text-text-tertiary"
                        >of {{ report.projects.length }},
                        {{ thresholdText(report.threshold) }}</span
                    >
                </StatCard>
            </dl>

            <div class="flex gap-1 text-sm" role="tablist">
                <button
                    type="button"
                    role="tab"
                    class="px-3 py-1 rounded-md"
                    :class="
                        view === 'projects'
                            ? 'bg-secondary text-text-primary'
                            : 'text-text-secondary'
                    "
                    :aria-selected="view === 'projects'"
                    @click="view = 'projects'">
                    By project
                </button>
                <button
                    type="button"
                    role="tab"
                    class="px-3 py-1 rounded-md"
                    :class="
                        view === 'clients'
                            ? 'bg-secondary text-text-primary'
                            : 'text-text-secondary'
                    "
                    :aria-selected="view === 'clients'"
                    data-testid="plan_vs_actual_by_client"
                    @click="view = 'clients'">
                    By client
                </button>
            </div>

            <div
                class="overflow-x-auto rounded-lg border border-card-border bg-card-background"
                data-testid="plan_vs_actual_table">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-card-background-separator text-text-secondary">
                            <th class="px-3 py-2 text-left font-medium">
                                {{ view === 'projects' ? 'Project' : 'Client' }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">Planned</th>
                            <th class="px-3 py-2 text-right font-medium">Tracked</th>
                            <th class="px-3 py-2 text-right font-medium">
                                <span class="inline-flex items-center gap-1">
                                    Variance
                                    <InfoTip label="Variance" :text="VARIANCE_INFO" />
                                </span>
                            </th>
                            <th class="px-3 py-2 text-right font-medium">Variance %</th>
                            <th class="px-3 py-2 text-left font-medium">Status</th>
                            <template v-if="showMoney">
                                <!-- A8: say which money this is, in the organization currency -->
                                <th class="px-3 py-2 text-right font-medium">
                                    Planned billable ({{ currencyCode }})
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Actual billable ({{ currencyCode }})
                                </th>
                                <th class="px-3 py-2 text-right font-medium">Cost</th>
                                <th class="px-3 py-2 text-right font-medium">Margin</th>
                            </template>
                        </tr>
                    </thead>
                    <tbody v-if="isLoading">
                        <tr>
                            <td colspan="10" class="py-8 text-center">
                                <LoadingSpinner class="inline-block" />
                            </td>
                        </tr>
                    </tbody>
                    <tbody v-else-if="view === 'projects' && groups.length === 0">
                        <tr>
                            <td colspan="10" class="px-3 py-6 text-center text-text-secondary">
                                No projects with a plan match these filters.
                            </td>
                        </tr>
                    </tbody>
                    <template v-else-if="view === 'projects'">
                        <tbody v-for="group in groups" :key="group.client.client_id ?? 'none'">
                            <tr class="bg-tertiary/50">
                                <td
                                    colspan="10"
                                    class="px-3 py-1.5 text-xs font-semibold text-text-secondary">
                                    {{ group.client.client_name ?? 'No client' }}
                                </td>
                            </tr>
                            <tr
                                v-for="project in group.projects"
                                :key="project.project_id"
                                class="border-b border-card-background-separator"
                                data-testid="plan_vs_actual_project">
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2">
                                        <span
                                            class="size-2 shrink-0 rounded-full"
                                            :style="{ backgroundColor: project.color }"></span>
                                        <a
                                            v-if="projectUrl(project.project_id)"
                                            :href="projectUrl(project.project_id) ?? undefined"
                                            class="hover:underline"
                                            >{{ project.name }}</a
                                        >
                                        <span v-else>{{ project.name }}</span>
                                        <Flag
                                            v-if="project.flagged"
                                            class="size-3.5 text-red-500"
                                            aria-label="Flagged" />
                                    </div>
                                    <div class="pl-4 text-xs text-text-tertiary">
                                        <template v-if="project.plan_source === 'baseline'"
                                            >Baseline</template
                                        >
                                        <template v-else-if="project.plan_source === 'version'"
                                            >Version {{ project.version_number }}</template
                                        >
                                        <template v-else>Live plan</template>
                                        <template v-if="project.is_archived"> · archived</template>
                                    </div>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ formatHours(project.planned_seconds) }}
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ formatHours(project.actual_seconds) }}
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ formatHours(project.variance_seconds, true) }}
                                </td>
                                <td
                                    class="px-3 py-2 text-right tabular-nums"
                                    :class="varianceClass(project)"
                                    data-testid="plan_vs_actual_variance">
                                    {{ formatVariancePercent(project.variance_percent) }}
                                </td>
                                <td class="px-3 py-2">
                                    <span
                                        class="text-xs px-2 py-0.5 rounded-full whitespace-nowrap"
                                        :class="VARIANCE_STATUS_CLASS[project.status]">
                                        {{ VARIANCE_STATUS_LABEL[project.status] }}
                                    </span>
                                </td>
                                <template v-if="showMoney">
                                    <td class="px-3 py-2 text-right tabular-nums">
                                        {{ money(project.money?.planned_billable) }}
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">
                                        {{ money(project.money?.actual_billable) }}
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">
                                        {{ money(project.money?.actual_cost) }}
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">
                                        {{ money(project.money?.actual_margin) }}
                                    </td>
                                </template>
                            </tr>
                        </tbody>
                    </template>
                    <tbody v-else>
                        <tr
                            v-for="client in clientRows"
                            :key="client.client_id ?? 'none'"
                            class="border-b border-card-background-separator"
                            data-testid="plan_vs_actual_client">
                            <td class="px-3 py-2">
                                <div class="flex items-center gap-2">
                                    {{ client.client_name ?? 'No client' }}
                                    <Flag
                                        v-if="client.flagged"
                                        class="size-3.5 text-red-500"
                                        aria-label="Flagged" />
                                </div>
                                <div class="text-xs text-text-tertiary">
                                    {{ client.project_count }}
                                    {{ client.project_count === 1 ? 'project' : 'projects' }}
                                    <template v-if="client.flagged_project_count > 0">
                                        · {{ client.flagged_project_count }} flagged</template
                                    >
                                </div>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ formatHours(client.planned_seconds) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ formatHours(client.actual_seconds) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ formatHours(client.variance_seconds, true) }}
                            </td>
                            <td
                                class="px-3 py-2 text-right tabular-nums"
                                :class="varianceClass(client)">
                                {{ formatVariancePercent(client.variance_percent) }}
                            </td>
                            <td class="px-3 py-2">
                                <span
                                    class="text-xs px-2 py-0.5 rounded-full whitespace-nowrap"
                                    :class="VARIANCE_STATUS_CLASS[client.status]">
                                    {{ VARIANCE_STATUS_LABEL[client.status] }}
                                </span>
                            </td>
                            <template v-if="showMoney">
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ money(client.money?.planned_billable) }}
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ money(client.money?.actual_billable) }}
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ money(client.money?.actual_cost) }}
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    {{ money(client.money?.actual_margin) }}
                                </td>
                            </template>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-if="report" class="text-xs text-text-tertiary">
                Planned time up to
                {{ report.to }} against tracked time in the same weeks. Projects are
                {{ thresholdText(report.threshold) }}, or when time is tracked without a plan. The
                threshold is an organization setting.
            </p>
        </MainContainer>
    </AppLayout>
</template>
