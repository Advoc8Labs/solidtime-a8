<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ChevronLeftIcon, ChevronRightIcon, PlusIcon } from '@heroicons/vue/20/solid';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Card from '@/Components/Common/Card.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { formatCents } from '@/packages/ui/src/utils/money';
import { getOrganizationCurrencyString } from '@/utils/money';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canPlanResourcing, canViewResourcingCosts } from '@/utils/permissions';
import type { CreateAllocationBody, PlanCell, PlanLine } from '@/packages/api/src';
import PlanGrid from './PlanGrid.vue';
import PlanAddModal from './PlanAddModal.vue';
import PlanEmptyState from './PlanEmptyState.vue';
import PlanImportMenu from './PlanImportMenu.vue';
import PlanProjectWindow from './PlanProjectWindow.vue';
import ShowMoneyToggle from './ShowMoneyToggle.vue';
import { useShowMoneySetting } from './useShowMoney';
import PlanVersionBanner from './PlanVersionBanner.vue';
import PlanHistoryPanel from './PlanHistoryPanel.vue';
import PlanShiftDialog from './PlanShiftDialog.vue';
import { usePlanShiftFlow } from './usePlanVersions';
import {
    WEEKS_PER_PAGE,
    mondayOf,
    pageStart,
    periodsForPage,
    rangeOfPeriods,
    type PlanAddMode,
    type PlanRowAction,
    type PlanViewMode,
} from './planGrid';
import { useProjectPlanQuery, usePlanEditor } from './useProjectPlan';

const props = defineProps<{
    projectId: string;
}>();

const dayjs = getDayJsInstance();
const canPlan = canPlanResourcing();
const canSeeCosts = canViewResourcingCosts();
const readonly = !canPlan;

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);

const mode = ref<PlanViewMode>('weeks');
/** The first week of the visible page; null until the plan told us its window. */
const pageStartWeek = ref<string | null>(null);
const showMoneySetting = useShowMoneySetting();
const showMoney = computed(() => canSeeCosts && showMoneySetting.value);

const currentWeek = mondayOf(dayjs().format('YYYY-MM-DD'));

const explicitRange = computed(() =>
    pageStartWeek.value ? rangeOfPeriods(periodsForPage(mode.value, pageStartWeek.value)) : null
);

const { plan, isLoading, isError } = useProjectPlanQuery(() => props.projectId, explicitRange);

const startWeek = computed(() => pageStartWeek.value ?? plan.value?.weeks[0] ?? currentWeek);
const periods = computed(() => periodsForPage(mode.value, startWeek.value));

// The default range (no from/to) is the project window. Pin the page to 12 weeks from its start, so paging
// and the capacity data line up with the columns.
watch(plan, (value) => {
    if (!value || pageStartWeek.value) return;
    if (value.weeks.length !== WEEKS_PER_PAGE) {
        pageStartWeek.value = value.weeks[0] ?? currentWeek;
    }
});

function setMode(next: PlanViewMode) {
    if (mode.value === next) return;
    const start = startWeek.value;
    mode.value = next;
    pageStartWeek.value = periodsForPage(next, start)[0]!.weeks[0] ?? start;
}

function page(direction: 1 | -1) {
    pageStartWeek.value = pageStart(mode.value, startWeek.value, direction);
}

function goToToday() {
    pageStartWeek.value = periodsForPage(mode.value, currentWeek)[0]!.weeks[0] ?? currentWeek;
}

const pageLabel = computed(() => {
    const weeks = periods.value.flatMap((period) => period.weeks);
    if (weeks.length === 0) return '';
    const first = dayjs(weeks[0]);
    const last = dayjs(weeks[weeks.length - 1]).add(6, 'day');
    return `${first.format('MMM D')} – ${last.format('MMM D, YYYY')}`;
});

const editor = usePlanEditor(() => props.projectId, plan);
// R7: changing the project dates on a plan with lines asks what to do with the hours.
const shiftFlow = usePlanShiftFlow(plan, editor);
const { show: showShiftDialog } = shiftFlow;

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

// ---------------------------------------------------------------------------------------------
// Edits
// ---------------------------------------------------------------------------------------------

function ignore() {
    // Errors are shown as notifications by the editor.
}

function onEdit(cells: PlanCell[], options: { label?: string; toast?: boolean }) {
    editor.editCells(cells, options);
}

function onSetTotal(line: PlanLine, seconds: number) {
    editor.setTotal(line, seconds).catch(ignore);
}

function onRowAction(line: PlanLine, action: PlanRowAction) {
    switch (action.type) {
        case 'shift':
            editor.shift(line, action.weeks).catch(ignore);
            break;
        case 'stretch':
            editor
                .stretch(line, { ends_on: action.ends_on, starts_on: action.starts_on })
                .catch(ignore);
            break;
        case 'spread':
            editor.spread(line).catch(ignore);
            break;
        case 'split':
            editor
                .split(
                    line,
                    action.member_id
                        ? { percent: action.percent, member_id: action.member_id }
                        : { percent: action.percent, role_label: action.role_label }
                )
                .catch(ignore);
            break;
        case 'tentative':
            editor
                .updateLine(
                    line,
                    { is_tentative: action.value },
                    action.value ? 'Marked tentative' : 'Marked firm'
                )
                .catch(ignore);
            break;
        case 'note':
            editor.updateLine(line, { note: action.note }, 'Note saved').catch(ignore);
            break;
        case 'assign':
            openAddModal('assign', line);
            break;
        case 'remove':
            editor.remove(line).catch(ignore);
            break;
    }
}

// ---------------------------------------------------------------------------------------------
// Add modal
// ---------------------------------------------------------------------------------------------

const addModal = ref<InstanceType<typeof PlanAddModal> | null>(null);
const showAddModal = ref(false);
const addMode = ref<PlanAddMode>('person');
const assignLine = ref<PlanLine | null>(null);

function openAddModal(nextMode: PlanAddMode, line: PlanLine | null = null) {
    addMode.value = nextMode;
    assignLine.value = line;
    showAddModal.value = true;
}

function onCreate(body: CreateAllocationBody) {
    editor
        .createLine(body)
        .then(() => addModal.value?.done(true))
        .catch(() => addModal.value?.done(false));
}

function onAssign(line: PlanLine, memberId: string) {
    editor
        .updateLine(line, { member_id: memberId }, 'Person assigned')
        .then(() => addModal.value?.done(true))
        .catch(() => addModal.value?.done(false));
}

// ---------------------------------------------------------------------------------------------
// Undo shortcut (Ctrl/Cmd+Z) while focus is in the plan tab or on the page body, not in a text field
// ---------------------------------------------------------------------------------------------

const root = ref<HTMLElement | null>(null);

function onKeydown(event: KeyboardEvent) {
    if (!(event.ctrlKey || event.metaKey) || event.shiftKey || event.key.toLowerCase() !== 'z') {
        return;
    }
    const target = event.target as HTMLElement | null;
    if (!target) return;
    if (target.closest('input, textarea, select, [contenteditable="true"], [role="dialog"]'))
        return;
    if (target !== document.body && !root.value?.contains(target)) return;
    if (editor.undoCount.value === 0) return;
    event.preventDefault();
    editor.undo().catch(ignore);
}

onMounted(() => document.addEventListener('keydown', onKeydown));

// ---------------------------------------------------------------------------------------------
// "Open in plan" from the Tracking tab: ?line=<allocation id> highlights that line and focuses its menu
// ---------------------------------------------------------------------------------------------

const lineToOpen = ref(new URLSearchParams(window.location.search).get('line'));
watch(
    [plan, root],
    async ([value, element]) => {
        const id = lineToOpen.value;
        if (!id || !value || !element) return;
        lineToOpen.value = null;
        const url = new URL(window.location.href);
        url.searchParams.delete('line');
        window.history.replaceState(window.history.state, '', url);
        await nextTick();
        const row = element.querySelector<HTMLElement>(`tr[data-line-id="${CSS.escape(id)}"]`);
        if (!row) return;
        row.scrollIntoView?.({ block: 'center' });
        row.querySelector<HTMLElement>('button[aria-label^="Actions for"]')?.focus();
        const highlight = ['outline', 'outline-2', '-outline-offset-2', 'outline-accent-400'];
        row.classList.add(...highlight);
        setTimeout(() => row.classList.remove(...highlight), 4000);
    },
    { immediate: true }
);
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div ref="root" class="space-y-3" data-testid="plan_tab">
        <div v-if="isLoading && !plan" class="flex justify-center py-10">
            <LoadingSpinner />
        </div>
        <p v-else-if="isError && !plan" class="py-6 text-sm text-text-secondary">
            The plan could not be loaded.
        </p>
        <template v-else-if="plan">
            <div class="flex flex-wrap items-center gap-3">
                <PlanProjectWindow
                    :project="plan.project"
                    :readonly="readonly"
                    :latest-version="plan.latest_version"
                    @save="shiftFlow.save" />
                <div class="flex-1"></div>
                <span v-if="editor.saving.value" class="text-xs text-text-tertiary">Saving…</span>
                <PlanHistoryPanel
                    v-if="plan.latest_version"
                    :project-id="projectId"
                    :show-money="showMoney"
                    :format-money="formatMoney" />
            </div>

            <PlanVersionBanner
                :plan="plan"
                :show-money="showMoney"
                :format-money="formatMoney"
                :flush="editor.flush" />

            <PlanEmptyState
                v-if="plan.lines.length === 0"
                :plan="plan"
                :can-plan="canPlan"
                @add-person="openAddModal('person')" />

            <template v-else>
                <div class="flex flex-wrap items-center gap-3">
                    <div
                        class="flex rounded-md border border-input-border overflow-hidden text-xs"
                        role="radiogroup"
                        aria-label="View">
                        <button
                            v-for="option in ['weeks', 'months'] as const"
                            :key="option"
                            type="button"
                            role="radio"
                            :aria-checked="mode === option"
                            class="px-3 py-1.5 capitalize first:border-r border-input-border"
                            :class="
                                mode === option
                                    ? 'bg-tab-background text-text-primary font-semibold'
                                    : 'text-text-secondary hover:text-text-primary'
                            "
                            @click="setMode(option)">
                            {{ option }}
                        </button>
                    </div>
                    <ShowMoneyToggle v-if="canSeeCosts" v-model="showMoneySetting" />
                    <div class="flex items-center gap-1 text-xs text-text-secondary">
                        <button
                            type="button"
                            class="rounded p-1 hover:bg-card-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :aria-label="
                                mode === 'weeks' ? 'Previous 12 weeks' : 'Previous 6 months'
                            "
                            @click="page(-1)">
                            <ChevronLeftIcon class="w-4" />
                        </button>
                        <span class="tabular-nums">{{ pageLabel }}</span>
                        <button
                            type="button"
                            class="rounded p-1 hover:bg-card-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :aria-label="mode === 'weeks' ? 'Next 12 weeks' : 'Next 6 months'"
                            @click="page(1)">
                            <ChevronRightIcon class="w-4" />
                        </button>
                        <button
                            type="button"
                            class="ml-1 rounded px-1.5 py-0.5 hover:bg-card-background hover:text-text-primary"
                            @click="goToToday">
                            Today
                        </button>
                    </div>
                    <div class="flex-1"></div>
                    <template v-if="canPlan">
                        <SecondaryButton :icon="PlusIcon" @click="openAddModal('role')">
                            Add role
                        </SecondaryButton>
                        <PrimaryButton
                            type="button"
                            :icon="PlusIcon"
                            @click="openAddModal('person')">
                            Add person
                        </PrimaryButton>
                        <PlanImportMenu :plan="plan" />
                    </template>
                </div>

                <Card>
                    <PlanGrid
                        :plan="plan"
                        :periods="periods"
                        :mode="mode"
                        :pending="editor.pending.value"
                        :readonly="readonly"
                        :show-money="showMoney"
                        :current-week="currentWeek"
                        :format-money="formatMoney"
                        @edit="onEdit"
                        @set-total="onSetTotal"
                        @row-action="onRowAction"
                        @pick-person="(line) => openAddModal('assign', line)" />
                </Card>
                <p class="text-xs text-text-tertiary">
                    Type hours into a week, or a total to spread it evenly. Shift-click or drag to
                    select several cells and type once to fill them. Red outline: over capacity
                    across all projects. Hatched: leave or not available.
                    <template v-if="canPlan">Ctrl/⌘+Z undoes.</template>
                </p>
            </template>

            <PlanShiftDialog
                v-if="canPlan"
                v-model:show="showShiftDialog"
                :change="shiftFlow.change.value"
                :fit-count="shiftFlow.fitCount.value"
                :busy="shiftFlow.busy.value"
                @confirm="shiftFlow.confirm" />

            <PlanAddModal
                v-if="canPlan"
                ref="addModal"
                v-model:show="showAddModal"
                :plan="plan"
                :mode="addMode"
                :line="assignLine"
                @create="onCreate"
                @assign="onAssign" />
        </template>

        <slot></slot>
    </div>
</template>
