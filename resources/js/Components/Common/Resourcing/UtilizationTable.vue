<script setup lang="ts">
import { computed, type Component } from 'vue';
import { Armchair, Flame, Gauge, OctagonAlert, Shuffle, TrendingDown } from '@lucide/vue';
import { twMerge } from 'tailwind-merge';
import type { UtilizationPerson, UtilizationReport } from '@/packages/api/src';
import UtilizationCapBar from './UtilizationCapBar.vue';
import UtilizationSparkline from './UtilizationSparkline.vue';
import {
    FLAG_META,
    FLAG_ORDER,
    TONE_TEXT_CLASS,
    cellClass,
    cellView,
    contractCapUsage,
    employmentTypeLabel,
    formatPercent,
    groupByDepartment,
    monthLabel,
    monthPhase,
    sortedFlags,
    targetSourceLabel,
    totalsCellView,
    trendValues,
    type CellView,
    type UtilizationFlag,
} from './utilizationReport';

const props = defineProps<{
    report: UtilizationReport | null;
    /** Months to show before the first response. */
    months: string[];
    loading: boolean;
    selected: { memberId: string; month: string } | null;
    /** Amber band in points under the target (organization setting) */
    amberPoints?: number;
}>();

const emit = defineEmits<{
    select: [person: UtilizationPerson, month: string];
}>();

const FLAG_ICONS: Record<UtilizationFlag, Component> = {
    under_target: TrendingDown,
    over_capacity: Flame,
    off_plan: Shuffle,
    bench: Armchair,
    cap_near: Gauge,
    cap_over: OctagonAlert,
};

const months = computed(() => props.report?.months ?? props.months);
const currentMonth = computed(() => props.report?.current_month ?? '');
const groups = computed(() => groupByDepartment(props.report?.people ?? []));
const showGroups = computed(() => groups.value.length > 1 || groups.value[0]?.key !== '');

function view(person: UtilizationPerson, month: string): CellView {
    return cellView(
        person.months?.[month],
        monthPhase(month, currentMonth.value),
        person.target,
        props.amberPoints
    );
}

function totals(month: string): CellView {
    return props.report
        ? totalsCellView(props.report, month, props.amberPoints)
        : cellView(undefined, 'past', null);
}

function cap(person: UtilizationPerson) {
    return contractCapUsage(person, months.value, currentMonth.value);
}

function trend(person: UtilizationPerson) {
    return trendValues(person, months.value, currentMonth.value);
}

function trendLabel(person: UtilizationPerson): string {
    const values = trend(person)
        .map((value, index) => `${monthLabel(months.value[index] ?? '')}: ${formatPercent(value)}`)
        .join(', ');
    return `Utilization trend. ${values}`;
}

function cellTitle(person: UtilizationPerson, month: string): string {
    const cell = view(person, month);
    const parts = [`${person.name} · ${monthLabel(month)}`];
    if (cell.isPlanned) {
        parts.push(`Planned ${formatPercent(cell.main)}`);
    } else {
        parts.push(`Utilized ${formatPercent(cell.main)}`);
        if (cell.planned !== null) parts.push(`planned ${formatPercent(cell.planned)}`);
    }
    if (person.target !== null) parts.push(`target ${person.target}%`);
    for (const flag of sortedFlags(cell.flags)) {
        parts.push(FLAG_META[flag].label);
    }
    return parts.join(' · ');
}

function isSelected(person: UtilizationPerson, month: string): boolean {
    return props.selected?.memberId === person.member_id && props.selected.month === month;
}
</script>

<template>
    <div class="space-y-2">
        <div class="overflow-x-auto rounded-lg border border-card-border bg-card-background">
            <table
                class="w-full text-sm border-separate border-spacing-0"
                data-testid="utilization_table">
                <thead>
                    <tr>
                        <th
                            scope="col"
                            class="sticky left-0 z-10 bg-card-background text-left font-medium text-text-secondary px-4 py-2 border-b border-card-background-separator min-w-72">
                            Person
                        </th>
                        <th
                            v-for="month in months"
                            :key="month"
                            scope="col"
                            :class="
                                twMerge(
                                    'font-medium text-text-secondary px-1 py-2 border-b border-card-background-separator min-w-24 text-center whitespace-nowrap',
                                    month === currentMonth && 'text-text-primary'
                                )
                            ">
                            {{ monthLabel(month) }}
                            <span
                                v-if="month > currentMonth && currentMonth !== ''"
                                class="block text-[10.5px] font-normal text-text-tertiary"
                                >planned</span
                            >
                            <span
                                v-else-if="month === currentMonth"
                                class="block text-[10.5px] font-normal text-text-tertiary"
                                >to date</span
                            >
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!loading && report && report.people.length === 0">
                        <td
                            :colspan="months.length + 1"
                            class="px-4 py-8 text-center text-text-tertiary">
                            No people match these filters.
                        </td>
                    </tr>
                    <template v-for="group in groups" :key="group.key">
                        <tr v-if="showGroups">
                            <th
                                scope="rowgroup"
                                :colspan="months.length + 1"
                                class="sticky left-0 bg-secondary text-left text-xs font-semibold uppercase tracking-wide text-text-secondary px-4 py-1.5 border-b border-card-background-separator">
                                {{ group.label }}
                            </th>
                        </tr>
                        <tr
                            v-for="person in group.people"
                            :key="person.member_id"
                            data-testid="utilization_row"
                            :data-member-id="person.member_id">
                            <th
                                scope="row"
                                class="sticky left-0 z-10 bg-card-background text-left font-medium px-4 py-2 border-b border-card-background-separator">
                                <div class="flex items-center gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2">
                                            <span class="text-text-primary truncate">{{
                                                person.name
                                            }}</span>
                                            <span
                                                class="text-xs px-1.5 py-0.5 rounded-full bg-secondary text-text-secondary whitespace-nowrap"
                                                >{{
                                                    employmentTypeLabel(person.employment_type)
                                                }}</span
                                            >
                                            <span
                                                v-if="person.is_placeholder"
                                                class="text-xs px-1.5 py-0.5 rounded-full border border-card-border text-text-tertiary whitespace-nowrap"
                                                >placeholder</span
                                            >
                                        </div>
                                        <div
                                            class="flex items-center gap-1.5 text-xs font-normal text-text-tertiary">
                                            <span class="truncate">{{
                                                person.job_title ?? ''
                                            }}</span>
                                            <span v-if="person.job_title">·</span>
                                            <span
                                                class="whitespace-nowrap underline decoration-dotted underline-offset-2 cursor-help"
                                                :title="targetSourceLabel(person)"
                                                data-testid="utilization_target"
                                                >{{
                                                    person.target === null
                                                        ? 'No target'
                                                        : `Target ${person.target}%`
                                                }}</span
                                            >
                                        </div>
                                        <UtilizationCapBar :usage="cap(person)" />
                                    </div>
                                    <UtilizationSparkline
                                        :values="trend(person)"
                                        :target="person.target"
                                        :label="trendLabel(person)" />
                                </div>
                            </th>
                            <td
                                v-for="month in months"
                                :key="month"
                                class="p-0.5 border-b border-card-background-separator">
                                <button
                                    type="button"
                                    :title="cellTitle(person, month)"
                                    :aria-label="cellTitle(person, month)"
                                    :data-month="month"
                                    :data-tone="view(person, month).tone"
                                    data-testid="utilization_cell"
                                    :class="
                                        twMerge(
                                            'w-full h-12 rounded flex flex-col items-center justify-center leading-tight tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring hover:ring-1 hover:ring-card-border',
                                            cellClass(view(person, month)),
                                            view(person, month).isPlanned && 'italic',
                                            isSelected(person, month) && 'ring-2 ring-accent-500'
                                        )
                                    "
                                    @click="emit('select', person, month)">
                                    <span class="flex items-center gap-1">
                                        <span>{{ formatPercent(view(person, month).main) }}</span>
                                        <component
                                            :is="FLAG_ICONS[flag]"
                                            v-for="flag in sortedFlags(view(person, month).flags)"
                                            :key="flag"
                                            class="size-3 not-italic"
                                            :class="TONE_TEXT_CLASS[FLAG_META[flag].tone]"
                                            :data-flag="flag"
                                            aria-hidden="true" />
                                    </span>
                                    <span
                                        v-if="view(person, month).planned !== null"
                                        class="text-[10.5px] text-text-secondary"
                                        >plan {{ formatPercent(view(person, month).planned) }}</span
                                    >
                                    <span
                                        v-if="view(person, month).tentative"
                                        class="text-[10.5px] text-purple-600 dark:text-purple-300"
                                        >{{ view(person, month).tentative }}</span
                                    >
                                </button>
                            </td>
                        </tr>
                    </template>
                    <tr
                        v-if="report && report.people.length > 0"
                        class="font-semibold"
                        data-testid="utilization_totals">
                        <th
                            scope="row"
                            class="sticky left-0 z-10 bg-card-background text-left px-4 py-2 text-text-primary">
                            Total
                            <span class="block text-xs font-normal text-text-tertiary"
                                >against the blended target</span
                            >
                        </th>
                        <td v-for="month in months" :key="month" class="p-0.5">
                            <div
                                :class="
                                    twMerge(
                                        'w-full h-12 rounded flex flex-col items-center justify-center leading-tight tabular-nums',
                                        cellClass(totals(month)),
                                        totals(month).isPlanned && 'italic'
                                    )
                                ">
                                <span>{{ formatPercent(totals(month).main) }}</span>
                                <span
                                    v-if="totals(month).planned !== null"
                                    class="text-[10.5px] font-normal text-text-secondary"
                                    >plan {{ formatPercent(totals(month).planned) }}</span
                                >
                                <span
                                    v-if="totals(month).tentative"
                                    class="text-[10.5px] font-normal text-purple-600 dark:text-purple-300"
                                    >{{ totals(month).tentative }}</span
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <ul
            class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-text-tertiary"
            data-testid="utilization_flag_legend">
            <li
                v-for="flag in FLAG_ORDER"
                :key="flag"
                class="flex items-center gap-1"
                :title="FLAG_META[flag].description">
                <component
                    :is="FLAG_ICONS[flag]"
                    class="size-3"
                    :class="TONE_TEXT_CLASS[FLAG_META[flag].tone]"
                    aria-hidden="true" />
                {{ FLAG_META[flag].label }}
            </li>
        </ul>
    </div>
</template>
