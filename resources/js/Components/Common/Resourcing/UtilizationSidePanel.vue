<script setup lang="ts">
import { computed } from 'vue';
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from 'reka-ui';
import { XMarkIcon } from '@heroicons/vue/20/solid';
import { Dialog } from '@/packages/ui/src/dialog';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import { useMemberUtilizationQuery } from '@/utils/useUtilization';
import {
    FLAG_META,
    TONE_TEXT_CLASS,
    cellView,
    employmentTypeLabel,
    figureRows,
    flagDescription,
    formatPercent,
    formatUtilizationHours,
    longMonthLabel,
    monthPhase,
    projectActualSeconds,
    sortedFlags,
    targetSourceLabel,
} from './utilizationReport';

const props = defineProps<{
    memberId: string | null;
    month: string | null;
    showMoney: boolean;
    formatMoney: (cents: number) => string;
    /** Amber band in points under the target (organization setting) */
    amberPoints?: number;
}>();

const open = defineModel<boolean>('open', { required: true });

const { detail, isLoading, isError } = useMemberUtilizationQuery(
    () => (open.value ? props.memberId : null),
    () => (open.value ? props.month : null)
);

const phase = computed(() =>
    detail.value ? monthPhase(detail.value.month, detail.value.current_month) : 'past'
);
const headline = computed(() =>
    detail.value
        ? cellView(detail.value.figures, phase.value, detail.value.person.target, props.amberPoints)
        : null
);
const rows = computed(() => (detail.value ? figureRows(detail.value.figures, phase.value) : []));

const PLAN_ACCURACY_INFO =
    '1 − Σ|tracked − planned| ÷ Σ planned, over completed weeks this month, per project. Uses firm planned time; never below 0%.';
const flags = computed(() => sortedFlags(detail.value?.figures.flags ?? []));
const money = computed(() => (props.showMoney ? (detail.value?.figures.money ?? null) : null));

function moneyText(cents: number | null | undefined): string {
    return cents === null || cents === undefined ? '–' : props.formatMoney(cents);
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogPortal>
            <DialogOverlay class="fixed inset-0 z-50 bg-default-background/30 backdrop-blur-sm" />
            <DialogContent
                class="fixed inset-y-0 right-0 z-50 flex w-full max-w-lg flex-col border-l border-border-tertiary bg-default-background shadow-lg outline-none"
                data-testid="utilization_side_panel">
                <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3">
                    <div class="min-w-0">
                        <DialogTitle class="text-base font-semibold text-text-primary truncate">
                            {{ detail?.person.name ?? 'Utilization' }}
                        </DialogTitle>
                        <DialogDescription class="mt-1 text-xs text-text-secondary">
                            <template v-if="detail">
                                {{ longMonthLabel(detail.month) }}
                                <template v-if="phase === 'future'"> · planned</template>
                                <template v-else-if="phase === 'current'"> · to date</template>
                                <template v-if="detail.person.job_title">
                                    · {{ detail.person.job_title }}</template
                                >
                                · {{ employmentTypeLabel(detail.person.employment_type) }}
                            </template>
                            <template v-else-if="month">{{ longMonthLabel(month) }}</template>
                        </DialogDescription>
                    </div>
                    <DialogClose
                        class="rounded p-1 text-text-secondary hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        aria-label="Close">
                        <XMarkIcon class="w-5" />
                    </DialogClose>
                </div>
                <div class="flex-1 overflow-y-auto px-5 pb-5 space-y-5">
                    <div v-if="isLoading" class="flex justify-center py-8">
                        <LoadingSpinner />
                    </div>
                    <p v-else-if="isError" class="py-4 text-sm text-text-secondary">
                        The month could not be loaded.
                    </p>
                    <template v-else-if="detail && headline">
                        <!-- Headline -->
                        <div class="flex flex-wrap items-end gap-x-4 gap-y-1">
                            <div>
                                <div class="text-xs text-text-secondary">
                                    {{
                                        phase === 'future'
                                            ? 'Planned utilization'
                                            : phase === 'current'
                                              ? 'Utilized to date'
                                              : 'Utilized'
                                    }}
                                </div>
                                <div
                                    class="text-2xl font-semibold tabular-nums"
                                    :class="TONE_TEXT_CLASS[headline.tone]"
                                    data-testid="utilization_panel_value">
                                    {{ formatPercent(headline.main) }}
                                </div>
                                <div
                                    v-if="headline.fullMonth !== null"
                                    class="text-xs text-text-secondary"
                                    data-testid="utilization_panel_full_month">
                                    {{ formatPercent(headline.fullMonth) }} of full month
                                </div>
                            </div>
                            <div
                                class="flex flex-wrap items-center gap-1 text-xs text-text-secondary pb-1">
                                <Hint :text="targetSourceLabel(detail.person)" focusable>
                                    <span>{{
                                        detail.person.target === null
                                            ? 'No target'
                                            : `Target ${detail.person.target}%`
                                    }}</span>
                                </Hint>
                                <template v-if="headline.planned !== null">
                                    <span
                                        >· plan {{ formatPercent(headline.planned) }}</span
                                    ></template
                                >
                                <span
                                    >· plan accuracy
                                    {{ formatPercent(detail.person.plan_accuracy) }}</span
                                >
                                <InfoTip label="plan accuracy" :text="PLAN_ACCURACY_INFO" />
                            </div>
                        </div>
                        <ul v-if="flags.length > 0" class="flex flex-wrap gap-1.5">
                            <li v-for="flag in flags" :key="flag">
                                <Hint :text="flagDescription(flag, amberPoints)" focusable>
                                    <span
                                        class="text-xs px-2 py-0.5 rounded-full bg-secondary"
                                        :class="TONE_TEXT_CLASS[FLAG_META[flag].tone]">
                                        {{ FLAG_META[flag].label }}
                                    </span>
                                </Hint>
                            </li>
                        </ul>

                        <!-- Month figures -->
                        <section>
                            <h3 class="text-sm font-semibold text-text-primary pb-2">
                                Month figures
                            </h3>
                            <dl
                                class="grid grid-cols-2 gap-x-6 gap-y-1 text-sm"
                                data-testid="utilization_panel_figures">
                                <template v-for="row in rows" :key="row.key">
                                    <dt class="text-text-secondary">{{ row.label }}</dt>
                                    <dd
                                        class="text-right tabular-nums text-text-primary"
                                        :data-testid="`utilization_figure_${row.key}`">
                                        {{ row.value }}
                                    </dd>
                                </template>
                                <template v-if="money">
                                    <dt class="text-text-secondary">Revenue</dt>
                                    <dd class="text-right tabular-nums text-text-primary">
                                        {{ moneyText(money.revenue) }}
                                    </dd>
                                    <dt class="text-text-secondary">Cost</dt>
                                    <dd class="text-right tabular-nums text-text-primary">
                                        {{ moneyText(money.cost) }}
                                    </dd>
                                    <dt class="text-text-secondary">Margin</dt>
                                    <dd class="text-right tabular-nums text-text-primary">
                                        {{ moneyText(money.margin) }}
                                    </dd>
                                </template>
                            </dl>
                        </section>

                        <!-- Projects -->
                        <section>
                            <h3 class="text-sm font-semibold text-text-primary pb-2">Projects</h3>
                            <p
                                v-if="
                                    detail.projects.length === 0 && detail.no_project_seconds === 0
                                "
                                class="text-sm text-text-tertiary">
                                Nothing planned or tracked this month.
                            </p>
                            <table
                                v-else
                                class="w-full text-sm"
                                data-testid="utilization_panel_projects">
                                <thead>
                                    <tr class="text-xs text-text-secondary">
                                        <th scope="col" class="text-left font-medium py-1">
                                            Project
                                        </th>
                                        <th scope="col" class="text-right font-medium py-1">
                                            Planned
                                        </th>
                                        <th scope="col" class="text-right font-medium py-1">
                                            Actual
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="project in detail.projects"
                                        :key="project.project_id"
                                        data-testid="utilization_panel_project"
                                        :data-on-plan="project.on_plan"
                                        :class="
                                            project.on_plan
                                                ? ''
                                                : 'bg-amber-500/10 shadow-[inset_3px_0_0] shadow-amber-500'
                                        ">
                                        <td class="py-1.5 pl-1 pr-2">
                                            <div class="flex items-center gap-2 min-w-0">
                                                <span
                                                    class="inline-block size-2.5 rounded-full shrink-0"
                                                    :style="{
                                                        backgroundColor: project.color,
                                                    }"></span>
                                                <span class="truncate text-text-primary">{{
                                                    project.name
                                                }}</span>
                                                <span
                                                    v-if="project.is_internal"
                                                    class="text-[10.5px] px-1.5 rounded-full bg-secondary text-text-secondary"
                                                    >internal</span
                                                >
                                                <span
                                                    v-else-if="!project.is_billable"
                                                    class="text-[10.5px] px-1.5 rounded-full bg-secondary text-text-secondary"
                                                    >non-billable</span
                                                >
                                                <span
                                                    v-if="!project.on_plan"
                                                    class="text-[10.5px] px-1.5 rounded-full bg-amber-500/15 text-amber-500"
                                                    >off plan</span
                                                >
                                            </div>
                                            <div
                                                v-if="project.client_name"
                                                class="text-xs text-text-tertiary truncate pl-[18px]">
                                                {{ project.client_name }}
                                            </div>
                                        </td>
                                        <td class="py-1.5 text-right tabular-nums align-top">
                                            {{
                                                formatUtilizationHours(project.planned_firm_seconds)
                                            }}
                                            <span
                                                v-if="project.planned_tentative_seconds > 0"
                                                class="block text-[10.5px] text-purple-600 dark:text-purple-300"
                                                >+{{
                                                    formatUtilizationHours(
                                                        project.planned_tentative_seconds
                                                    )
                                                }}
                                                tent.</span
                                            >
                                        </td>
                                        <td class="py-1.5 pr-1 text-right tabular-nums align-top">
                                            {{
                                                formatUtilizationHours(
                                                    projectActualSeconds(project)
                                                )
                                            }}
                                            <span
                                                v-if="
                                                    project.actual_non_billable_seconds > 0 ||
                                                    project.actual_internal_seconds > 0
                                                "
                                                class="block text-[10.5px] text-text-tertiary"
                                                >{{
                                                    formatUtilizationHours(
                                                        project.actual_billable_seconds
                                                    )
                                                }}
                                                billable</span
                                            >
                                        </td>
                                    </tr>
                                    <tr
                                        v-if="detail.no_project_seconds > 0"
                                        class="bg-amber-500/10 shadow-[inset_3px_0_0] shadow-amber-500">
                                        <td class="py-1.5 pl-1 pr-2 text-text-secondary">
                                            Without a project
                                            <span class="text-[10.5px] text-text-tertiary"
                                                >(internal)</span
                                            >
                                        </td>
                                        <td class="py-1.5 text-right tabular-nums">0 h</td>
                                        <td class="py-1.5 pr-1 text-right tabular-nums">
                                            {{ formatUtilizationHours(detail.no_project_seconds) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                            <p class="pt-2 text-xs text-text-tertiary">
                                Planned is firm time. Highlighted: tracked time on projects without
                                a plan line.
                            </p>
                        </section>
                    </template>
                </div>
            </DialogContent>
        </DialogPortal>
    </Dialog>
</template>
