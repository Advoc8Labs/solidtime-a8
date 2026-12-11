<script setup lang="ts">
import { computed } from 'vue';
import { CalendarDaysIcon, ChartBarIcon } from '@heroicons/vue/20/solid';
import DashboardCard from '@/Components/Dashboard/DashboardCard.vue';
import type { MyResourcing } from '@/packages/api/src';
import { useCssVariable } from '@/packages/ui/src';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import {
    comingUpBars,
    formatLineProgress,
    formatPlanHours,
    progressPercent,
    sortPlanLines,
} from '@/Components/Dashboard/myPlan';

const props = defineProps<{
    plan: MyResourcing;
}>();

const accentColor = useCssVariable('--theme-color-chart');

const lines = computed(() => sortPlanLines(props.plan.lines));

const plannedTotal = computed(() =>
    props.plan.lines.reduce((sum, line) => sum + line.planned_seconds, 0)
);
const loggedTotal = computed(() =>
    props.plan.lines.reduce((sum, line) => sum + line.logged_seconds, 0)
);

const bars = computed(() => comingUpBars(props.plan.coming_up));

function weekLabel(weekStart: string): string {
    return getDayJsInstance()(weekStart).format('MMM D');
}
</script>

<template>
    <div class="grid gap-2 sm:gap-4 grid-cols-1 lg:grid-cols-5 items-stretch">
        <DashboardCard
            title="My plan · this week"
            :icon="CalendarDaysIcon"
            class="lg:col-span-3"
            data-testid="my_plan_card">
            <div
                class="px-3.5 py-2 text-xs text-text-secondary border-b border-card-background-separator">
                <span class="font-semibold text-text-primary">{{
                    formatPlanHours(loggedTotal)
                }}</span>
                logged of {{ formatPlanHours(plannedTotal) }} planned ·
                {{ formatPlanHours(plan.capacity_seconds) }} capacity
            </div>
            <div
                v-for="line in lines"
                :key="line.allocation_id"
                class="px-3.5 py-2 border-b border-card-background-separator last:border-0"
                data-testid="my_plan_line">
                <div class="flex items-center justify-between gap-3 text-sm">
                    <div class="flex items-center gap-2 min-w-0">
                        <div
                            class="w-2.5 h-2.5 rounded-full shrink-0"
                            :style="{ backgroundColor: line.project_color }"></div>
                        <span class="truncate text-text-primary">{{ line.project_name }}</span>
                        <span
                            v-if="line.client_name"
                            class="truncate text-text-tertiary hidden sm:inline"
                            >{{ line.client_name }}</span
                        >
                        <span
                            v-if="line.is_tentative"
                            class="text-xs text-text-tertiary italic shrink-0"
                            >tentative</span
                        >
                    </div>
                    <span class="text-text-secondary whitespace-nowrap shrink-0">{{
                        formatLineProgress(line)
                    }}</span>
                </div>
                <div class="mt-1.5 h-1 rounded-full bg-card-background-separator overflow-hidden">
                    <div
                        class="h-full rounded-full"
                        :style="{
                            width: progressPercent(line.logged_seconds, line.planned_seconds) + '%',
                            backgroundColor: line.project_color,
                        }"></div>
                </div>
            </div>
            <div
                v-if="plan.unplanned_logged_seconds > 0"
                class="px-3.5 py-2 flex items-center justify-between text-sm text-text-secondary">
                <span>Other time</span>
                <span class="whitespace-nowrap"
                    >{{ formatPlanHours(plan.unplanned_logged_seconds) }} · no plan</span
                >
            </div>
            <div
                v-if="lines.length === 0"
                class="px-3.5 py-6 text-center text-sm text-text-secondary">
                Nothing planned for you this week.
            </div>
        </DashboardCard>
        <DashboardCard title="Coming up" :icon="ChartBarIcon" class="lg:col-span-2">
            <div class="flex items-end gap-3 px-3.5 pt-3 pb-2 h-full min-h-[140px]">
                <div
                    v-for="bar in bars"
                    :key="bar.weekStart"
                    class="flex-1 flex flex-col items-center gap-1 text-xs h-full"
                    :title="`${formatPlanHours(bar.plannedSeconds)} planned of ${formatPlanHours(bar.capacitySeconds)} capacity`">
                    <span
                        :class="
                            bar.overCapacity ? 'text-red-500 font-semibold' : 'text-text-primary'
                        "
                        >{{ formatPlanHours(bar.plannedSeconds) }}</span
                    >
                    <div class="relative w-full flex-1 min-h-[72px]">
                        <div
                            class="absolute bottom-0 left-0 right-0 rounded-t"
                            :style="{
                                height: bar.plannedPercent + '%',
                                backgroundColor: 'rgba(' + accentColor + ',0.8)',
                            }"></div>
                        <div
                            v-if="bar.capacitySeconds > 0"
                            class="absolute left-0 right-0 border-t-2 border-dashed border-text-tertiary"
                            :style="{ bottom: bar.capacityPercent + '%' }"></div>
                    </div>
                    <span class="text-text-secondary whitespace-nowrap">{{
                        weekLabel(bar.weekStart)
                    }}</span>
                </div>
            </div>
            <div class="px-3.5 pb-2 text-xs text-text-tertiary">
                Planned hours · dashed line is your capacity
            </div>
        </DashboardCard>
    </div>
</template>
