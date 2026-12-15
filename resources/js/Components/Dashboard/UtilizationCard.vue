<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { ChartPieIcon } from '@heroicons/vue/20/solid';
import DashboardCard from '@/Components/Dashboard/DashboardCard.vue';
import type { UtilizationReport } from '@/packages/api/src';
import { formatPlanHours } from '@/Components/Dashboard/myPlan';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import {
    barPercent,
    monthElapsedShare,
    monthOf,
    personSummary,
    teamSummary,
    toneLabel,
    UTILIZATION_REPORT_URL,
    type UtilizationCardSummary,
    type UtilizationTone,
} from '@/Components/Dashboard/utilizationCard';

const props = defineProps<{
    /** team: everyone (utilization:view:all); own: only the viewer's row, no money */
    mode: 'team' | 'own';
    report: UtilizationReport;
    /** Today (YYYY-MM-DD) in the user's timezone */
    today: string;
}>();

const month = computed(() => monthOf(props.today));
const share = computed(() => monthElapsedShare(props.today));

const team = computed(() =>
    props.mode === 'team' ? teamSummary(props.report, month.value, share.value) : null
);
const own = computed(() =>
    props.mode === 'own' ? personSummary(props.report.people[0], month.value, share.value) : null
);
const summary = computed<UtilizationCardSummary | null>(() => team.value ?? own.value);

const title = computed(() =>
    props.mode === 'team' ? 'Team utilization · this month' : 'My utilization · this month'
);

const sourceLabels: Record<string, string> = {
    member: 'set for you',
    job_title: 'from your job title',
    department: 'from your department',
    employment_type: 'from your employment type',
};
const targetSource = computed(() => {
    const source = props.mode === 'own' ? props.report.people[0]?.target_source : null;
    return source ? (sourceLabels[source] ?? null) : null;
});

const toneClasses: Record<UtilizationTone, string> = {
    good: 'text-green-600 dark:text-green-400',
    close: 'text-amber-600 dark:text-amber-400',
    behind: 'text-red-600 dark:text-red-400',
    none: 'text-text-primary',
};
const barClasses: Record<UtilizationTone, string> = {
    good: 'bg-green-500',
    close: 'bg-amber-500',
    behind: 'bg-red-500',
    none: 'bg-text-tertiary',
};

// A8: what the percentage is, in plain words (same figures as the utilization report)
const utilizationExplanation = computed(() =>
    props.mode === 'team'
        ? "Billable hours so far ÷ the team's capacity for the whole month. The dashed line is the part of the target to reach by today."
        : 'Your billable hours so far ÷ your capacity for the whole month. The dashed line is the part of your target to reach by today.'
);

const behindNames = computed(() =>
    (team.value?.behindPace ?? []).map((person) => person.name).join(', ')
);
</script>

<template>
    <DashboardCard
        :title="title"
        :icon="ChartPieIcon"
        :data-testid="mode === 'team' ? 'team_utilization_card' : 'my_utilization_card'">
        <div v-if="summary" class="px-3.5 py-3 flex flex-col gap-3">
            <div class="flex items-baseline justify-between gap-3">
                <div class="flex items-baseline gap-2">
                    <span
                        class="text-2xl font-semibold tabular-nums"
                        :class="toneClasses[summary.tone]"
                        data-testid="utilization_value"
                        >{{ summary.utilization ?? 0 }}%</span
                    >
                    <span class="text-xs text-text-secondary">utilized to date</span>
                    <InfoTip label="utilization" :text="utilizationExplanation" />
                    <span
                        v-if="toneLabel(summary.tone)"
                        class="text-xs font-medium"
                        :class="toneClasses[summary.tone]"
                        data-testid="utilization_status"
                        >{{ toneLabel(summary.tone) }}</span
                    >
                </div>
                <span v-if="summary.target !== null" class="text-xs text-text-secondary text-right"
                    >{{ mode === 'team' ? 'blended target' : 'target' }}
                    <span class="font-semibold text-text-primary">{{ summary.target }}%</span></span
                >
                <span v-else class="text-xs text-text-tertiary">no target set</span>
            </div>

            <div>
                <div class="relative h-1.5 rounded-full bg-card-background-separator">
                    <div
                        class="h-full rounded-full"
                        :class="barClasses[summary.tone]"
                        :style="{
                            width: barPercent(summary.utilization, summary.target) + '%',
                        }"></div>
                    <Hint v-if="summary.target !== null" :text="`Target: ${summary.target}%`">
                        <div
                            tabindex="0"
                            :aria-label="`Target: ${summary.target}%`"
                            class="absolute -top-1 -bottom-1 border-l-2 border-text-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :style="{
                                left: barPercent(summary.target, summary.utilization) + '%',
                            }"></div>
                    </Hint>
                    <Hint
                        v-if="summary.expected !== null"
                        :text="`Expected by now: ${summary.expected}%`">
                        <div
                            tabindex="0"
                            :aria-label="`Expected by now: ${summary.expected}%`"
                            class="absolute -top-1 -bottom-1 border-l-2 border-dashed border-text-tertiary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :style="{
                                left:
                                    barPercent(
                                        summary.expected,
                                        summary.utilization,
                                        summary.target
                                    ) + '%',
                            }"></div>
                    </Hint>
                </div>
                <div v-if="summary.expected !== null" class="mt-1.5 text-xs text-text-tertiary">
                    {{ summary.expected }}% expected by now · dashed line
                    <template v-if="targetSource"> · target {{ targetSource }}</template>
                </div>
            </div>

            <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                <dt class="text-text-secondary">Billable</dt>
                <dd class="text-right tabular-nums text-text-primary">
                    {{ formatPlanHours(summary.billableSeconds) }}
                    <span v-if="summary.targetSeconds !== null" class="text-text-tertiary"
                        >of {{ formatPlanHours(summary.targetSeconds) }}</span
                    >
                </dd>
                <dt class="text-text-secondary">Capacity</dt>
                <dd class="text-right tabular-nums text-text-primary">
                    {{ formatPlanHours(summary.capacitySeconds) }}
                </dd>
                <dt class="text-text-secondary">Planned billable</dt>
                <dd class="text-right tabular-nums text-text-primary">
                    {{
                        summary.plannedUtilization !== null ? summary.plannedUtilization + '%' : '–'
                    }}
                </dd>
                <template v-if="team">
                    <dt class="text-text-secondary">Under target</dt>
                    <dd
                        class="text-right tabular-nums"
                        :class="team.behindPace.length > 0 ? 'text-red-600 dark:text-red-400' : ''"
                        data-testid="utilization_behind_count">
                        <Hint v-if="behindNames" :text="behindNames" focusable>
                            <span>{{ team.behindPace.length }} of {{ team.peopleCount }}</span>
                        </Hint>
                        <template v-else
                            >{{ team.behindPace.length }} of {{ team.peopleCount }}</template
                        >
                    </dd>
                </template>
            </dl>
        </div>
        <div v-else class="px-3.5 py-6 text-center text-sm text-text-secondary">
            No utilization figures for this month.
        </div>
        <div
            v-if="mode === 'team'"
            class="px-3.5 py-2 border-t border-card-background-separator text-sm">
            <Link
                :href="UTILIZATION_REPORT_URL"
                class="text-text-secondary hover:text-text-primary"
                data-testid="utilization_report_link"
                >Open utilization report →</Link
            >
        </div>
    </DashboardCard>
</template>
