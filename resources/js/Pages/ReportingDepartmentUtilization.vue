<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChartBarIcon } from '@heroicons/vue/20/solid';
import { Download } from '@lucide/vue';
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from 'reka-ui';
import { XMarkIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import ReportingTabNavbar from '@/Components/Common/Reporting/ReportingTabNavbar.vue';
import { Button } from '@/packages/ui/src/Buttons';
import { Dialog } from '@/packages/ui/src/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import ShowMoneyToggle from '@/Components/Common/Resourcing/ShowMoneyToggle.vue';
import { useShowMoneySetting } from '@/Components/Common/Resourcing/useShowMoney';
import { departmentsOf } from '@/Components/Common/Resourcing/teamView';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';
import { monthOf } from '@/Components/Common/Resourcing/utilizationReport';
import {
    BAND_CELL_CLASS,
    DEPARTMENT_UTILIZATION_COLUMNS,
    cellText,
    convertPeriod,
    hoursValue,
    periodLabel,
    periodOptions,
    toCsv,
    visibleColumns,
    type DepartmentColumn,
    type DepartmentRow,
    type PeriodType,
} from '@/Components/Common/Utilization/departmentUtilizationColumns';
import {
    useUtilizationSummaryMemberQuery,
    useUtilizationSummaryQuery,
} from '@/utils/useUtilization';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { formatCents } from '@/packages/ui/src/utils/money';
import { getOrganizationCurrencyString } from '@/utils/money';
import {
    canViewAllUtilization,
    canViewMembers,
    canViewOwnUtilization,
    canViewResourcingCosts,
} from '@/utils/permissions';
import type {
    MemberEmploymentType,
    UtilizationSummaryProject,
    UtilizationSummaryQuery,
    UtilizationSummaryRow,
} from '@/packages/api/src';

const ALL = 'all';

const canViewAll = canViewAllUtilization();
const canViewOwn = canViewOwnUtilization();
const ownMemberId = !canViewAll && canViewOwn ? (getCurrentMembershipId() ?? null) : null;
const canSeeReport = canViewAll || ownMemberId !== null;
const canSeeCosts = canViewResourcingCosts();

// Period: a month or a quarter
const currentMonth = monthOf(new Date());
const periodType = ref<PeriodType>('month');
const period = ref<string>(currentMonth);
const periodTypeValue = computed({
    get: () => periodType.value,
    set: (value: string) => {
        const type = value as PeriodType;
        period.value = convertPeriod(period.value, type, currentMonth);
        periodType.value = type;
    },
});
const periods = computed(() => {
    const options = periodOptions(periodType.value, currentMonth);
    return options.includes(period.value) ? options : [period.value, ...options];
});

// Filters
const department = ref<string | null>(null);
const type = ref<MemberEmploymentType | null>(null);
const includePlaceholders = ref(false);
const departmentValue = computed({
    get: () => department.value ?? ALL,
    set: (value: string) => {
        department.value = value === ALL ? null : value;
    },
});
const typeValue = computed({
    get: () => type.value ?? ALL,
    set: (value: string) => {
        type.value = value === ALL ? null : (value as MemberEmploymentType);
    },
});

const query = computed<UtilizationSummaryQuery>(() => {
    const params: UtilizationSummaryQuery = {
        period: period.value,
        include_placeholders: includePlaceholders.value ? 'true' : 'false',
    };
    if (department.value) params.department = department.value;
    if (type.value) params.type = type.value;
    if (ownMemberId) params.member_id = ownMemberId;
    return params;
});
const { summary, isLoading, isFetching, isError } = useUtilizationSummaryQuery(query, canSeeReport);

const { members } = useMembersQuery({ enabled: () => canViewAll && canViewMembers() });
const departments = computed(() => departmentsOf(members.value));

// Money
const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const showMoneySetting = useShowMoneySetting();
const hasMoney = computed(() => canSeeCosts && summary.value?.totals.money !== undefined);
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

// Table
const columns = computed(() => visibleColumns(showMoney.value, DEPARTMENT_UTILIZATION_COLUMNS));
const rows = computed<DepartmentRow[]>(() =>
    (summary.value?.people ?? []).map((person) => ({ ...person, kind: 'person' as const }))
);
const totalsRow = computed<DepartmentRow | null>(() =>
    summary.value ? { ...summary.value.totals, kind: 'totals' as const } : null
);
const amberPoints = computed(
    () => summary.value?.amber_points ?? organization.value?.utilization_amber_points ?? 10
);

function cellClass(column: DepartmentColumn, row: DepartmentRow): string {
    const align = column.format === 'text' ? 'text-left' : 'text-right tabular-nums';
    return column.banded ? `${align} ${BAND_CELL_CLASS[row.band]}` : align;
}

function exportCsv() {
    if (!summary.value) return;
    const csv = toCsv(summary.value.people, summary.value.totals, columns.value);
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `utilization-${department.value ?? 'all'}-${period.value}.csv`
        .toLowerCase()
        .replace(/[^a-z0-9.-]+/g, '-');
    link.click();
    URL.revokeObjectURL(url);
}

const partialNotice = computed(() => {
    if (!summary.value) return '';
    const counted = summary.value.counted_months.length;
    const total = summary.value.months.length;
    const months = counted < total ? ` (${counted} of ${total} months counted)` : '';
    // A8: utilization is shown so far (against capacity to date) and in full in the cell hint
    return `${periodLabel(summary.value.period)} is not over yet: hours are to date${months}. Utilization and variance are so far, against the capacity up to today; hover a cell for the full period.`;
});
const isPartial = computed(() => summary.value?.is_partial ?? false);
function cellHint(column: DepartmentColumn, row: DepartmentRow): string | null {
    return column.hint ? column.hint(row, isPartial.value) : null;
}
const PLACEHOLDERS_INFO =
    'Include placeholder people (unfilled roles you plan with) in the list and totals.';

function projectNote(project: UtilizationSummaryProject): string {
    return [project.client_name, project.is_internal ? 'internal' : null]
        .filter((part) => part)
        .join(' · ');
}

// Drill-down: hours by project of one person
const selected = ref<UtilizationSummaryRow | null>(null);
const panelOpen = ref(false);
function openPerson(row: DepartmentRow) {
    if (row.kind !== 'person') return;
    selected.value = row;
    panelOpen.value = true;
}
const { projects, isLoading: projectsLoading } = useUtilizationSummaryMemberQuery(
    () => (panelOpen.value ? (selected.value?.member_id ?? null) : null),
    () => (panelOpen.value ? period.value : null)
);
</script>

<template>
    <AppLayout title="Department utilization" data-testid="department_utilization_view">
        <MainContainer
            class="h-14 sm:h-16 border-b border-default-background-separator flex flex-wrap gap-y-3 justify-between items-center">
            <div class="flex items-center space-x-3 sm:space-x-6">
                <PageTitle :icon="ChartBarIcon" title="Reporting"></PageTitle>
                <ReportingTabNavbar
                    active="departments"
                    class="hidden sm:flex"></ReportingTabNavbar>
            </div>
        </MainContainer>
        <MainContainer class="sm:hidden py-2 border-b border-default-background-separator">
            <ReportingTabNavbar active="departments"></ReportingTabNavbar>
        </MainContainer>

        <MainContainer v-if="!canSeeReport" class="py-10">
            <p class="text-sm text-text-secondary">
                You do not have access to the utilization report.
            </p>
        </MainContainer>

        <MainContainer v-else class="py-4 space-y-4">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <Select v-model="periodTypeValue">
                    <SelectTrigger size="sm" class="w-28" aria-label="Period type">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="month">Month</SelectItem>
                        <SelectItem value="quarter">Quarter</SelectItem>
                    </SelectContent>
                </Select>
                <Select v-model="period">
                    <SelectTrigger size="sm" class="w-32" aria-label="Period">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem v-for="option in periods" :key="option" :value="option">
                            {{ periodLabel(option) }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <template v-if="canViewAll">
                    <Select v-model="departmentValue">
                        <SelectTrigger size="sm" class="w-44" aria-label="Department">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ALL">All departments</SelectItem>
                            <SelectItem v-for="name in departments" :key="name" :value="name">
                                {{ name }}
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
                                v-model="includePlaceholders"
                                type="checkbox"
                                name="departmentUtilizationPlaceholders"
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
                    test-id="department_utilization_show_money" />
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!summary"
                    data-testid="department_utilization_export"
                    @click="exportCsv">
                    <Download class="size-4" /> CSV
                </Button>
            </div>

            <p v-if="summary?.is_partial" class="text-xs text-text-tertiary">
                {{ partialNotice }}
            </p>

            <p v-if="isError && !summary" class="py-6 text-sm text-text-secondary">
                The utilization could not be loaded.
            </p>

            <div
                class="overflow-x-auto rounded-lg border border-card-border bg-card-background"
                data-testid="department_utilization_table">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-card-background-separator text-text-secondary">
                            <th
                                v-for="column in columns"
                                :key="column.key"
                                class="px-3 py-2 font-medium whitespace-nowrap"
                                :class="column.format === 'text' ? 'text-left' : 'text-right'">
                                <span
                                    class="inline-flex items-center gap-1"
                                    :class="column.format === 'text' ? '' : 'justify-end'">
                                    {{ column.header }}
                                    <InfoTip
                                        v-if="column.info"
                                        :label="column.header"
                                        :text="column.info" />
                                </span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="isLoading">
                            <td :colspan="columns.length" class="py-8 text-center">
                                <LoadingSpinner class="inline-block" />
                            </td>
                        </tr>
                        <tr v-else-if="rows.length === 0">
                            <td
                                :colspan="columns.length"
                                class="px-3 py-6 text-center text-text-secondary">
                                Nobody matches these filters.
                            </td>
                        </tr>
                        <tr
                            v-for="row in rows"
                            v-else
                            :key="row.kind === 'person' ? row.member_id : 'totals'"
                            class="border-b border-card-background-separator cursor-pointer hover:bg-tertiary"
                            tabindex="0"
                            data-testid="department_utilization_row"
                            @click="openPerson(row)"
                            @keydown.enter="openPerson(row)">
                            <td
                                v-for="column in columns"
                                :key="column.key"
                                class="px-3 py-2 whitespace-nowrap"
                                :class="cellClass(column, row)"
                                :data-testid="`department_utilization_${column.key}`"
                                :data-hint="cellHint(column, row) ?? undefined">
                                <Hint v-if="cellHint(column, row)" :text="cellHint(column, row)">
                                    <span class="underline decoration-dotted underline-offset-2">{{
                                        cellText(column, row, formatMoney)
                                    }}</span>
                                </Hint>
                                <span v-if="cellHint(column, row)" class="sr-only"
                                    >, {{ cellHint(column, row) }}</span
                                >
                                <template v-else>{{ cellText(column, row, formatMoney) }}</template>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot v-if="totalsRow && rows.length > 0">
                        <tr class="font-semibold text-text-primary">
                            <td
                                v-for="column in columns"
                                :key="column.key"
                                class="px-3 py-2 whitespace-nowrap"
                                :class="cellClass(column, totalsRow)"
                                :data-hint="cellHint(column, totalsRow) ?? undefined">
                                <Hint
                                    v-if="cellHint(column, totalsRow)"
                                    :text="cellHint(column, totalsRow)"
                                    focusable>
                                    <span class="underline decoration-dotted underline-offset-2">{{
                                        cellText(column, totalsRow, formatMoney)
                                    }}</span>
                                </Hint>
                                <template v-else>{{
                                    cellText(column, totalsRow, formatMoney)
                                }}</template>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="text-xs text-text-tertiary flex flex-wrap gap-x-3 gap-y-1">
                <span>Billable utilization (billable ÷ capacity) against target:</span>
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
                <span
                    >Non-billable includes internal time. Click a person for hours by project.</span
                >
            </div>
        </MainContainer>

        <Dialog v-model:open="panelOpen">
            <DialogPortal>
                <DialogOverlay
                    class="fixed inset-0 z-50 bg-default-background/30 backdrop-blur-sm" />
                <DialogContent
                    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-lg flex-col border-l border-border-tertiary bg-default-background shadow-lg outline-none"
                    data-testid="department_utilization_panel">
                    <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3">
                        <div class="min-w-0">
                            <DialogTitle class="text-base font-semibold text-text-primary truncate">
                                {{ selected?.name ?? 'Hours by project' }}
                            </DialogTitle>
                            <DialogDescription class="mt-1 text-xs text-text-secondary">
                                Hours by project · {{ periodLabel(period) }}
                            </DialogDescription>
                        </div>
                        <DialogClose
                            class="rounded p-1 text-text-secondary hover:text-text-primary"
                            aria-label="Close">
                            <XMarkIcon class="w-5" />
                        </DialogClose>
                    </div>
                    <div class="flex-1 overflow-y-auto px-5 pb-5">
                        <div v-if="projectsLoading" class="flex justify-center py-8">
                            <LoadingSpinner />
                        </div>
                        <p v-else-if="projects.length === 0" class="text-sm text-text-secondary">
                            No planned or tracked time in this period.
                        </p>
                        <table v-else class="w-full text-sm">
                            <thead>
                                <tr class="text-text-secondary">
                                    <th class="py-1.5 text-left font-medium">Project</th>
                                    <th class="py-1.5 text-right font-medium">Planned</th>
                                    <th class="py-1.5 text-right font-medium">Billable</th>
                                    <th class="py-1.5 text-right font-medium">Non-billable</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="project in projects"
                                    :key="project.project_id ?? 'none'"
                                    class="border-t border-card-background-separator"
                                    data-testid="department_utilization_project">
                                    <td class="py-1.5 pr-2">
                                        <div class="flex items-center gap-2">
                                            <span
                                                class="size-2 shrink-0 rounded-full"
                                                :style="{
                                                    backgroundColor: project.color ?? '#9ca3af',
                                                }"></span>
                                            <span class="truncate">{{ project.name }}</span>
                                        </div>
                                        <div
                                            v-if="project.client_name || project.is_internal"
                                            class="pl-4 text-xs text-text-tertiary">
                                            {{ projectNote(project) }}
                                        </div>
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ hoursValue(project.planned_seconds) }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ hoursValue(project.billable_seconds) }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{
                                            hoursValue(
                                                project.non_billable_seconds +
                                                    project.internal_seconds
                                            )
                                        }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </DialogContent>
            </DialogPortal>
        </Dialog>
    </AppLayout>
</template>
