<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ChatBubbleBottomCenterTextIcon, ExclamationTriangleIcon } from '@heroicons/vue/16/solid';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { PlanCell, PlanLine, PlanMemberWeek, ProjectPlan } from '@/packages/api/src';
import PlanRowMenu from './PlanRowMenu.vue';
import {
    adjustedFirmSeconds,
    buildRangeFill,
    displaySeconds,
    displayTotal,
    findSomeoneForLine,
    findSomeoneQueryString,
    formatHours,
    inRange,
    isLeaveWeek,
    isOverCapacity,
    lineWeekMap,
    moveExcessCells,
    parseHoursInput,
    periodCells,
    rangeOf,
    rangeSize,
    type GridPosition,
    type PlanPeriod,
    type PlanRowAction,
    type PlanViewMode,
} from './planGrid';
import { lineName } from './useProjectPlan';

const props = defineProps<{
    plan: ProjectPlan;
    periods: PlanPeriod[];
    mode: PlanViewMode;
    pending: ReadonlyMap<string, number>;
    readonly: boolean;
    showMoney: boolean;
    currentWeek: string;
    formatMoney: (cents: number) => string;
}>();

const emit = defineEmits<{
    edit: [cells: PlanCell[], options: { label?: string; toast?: boolean }];
    'set-total': [line: PlanLine, seconds: number];
    'row-action': [line: PlanLine, action: PlanRowAction];
    'pick-person': [line: PlanLine];
}>();

const dayjs = getDayJsInstance();

/** Column -1 is the Total column; 0… are the periods. */
const TOTAL_COL = -1;

const lines = computed(() => props.plan.lines);
const lineIds = computed(() => lines.value.map((line) => line.id));
const plannedMemberIds = computed(() =>
    lines.value.map((line) => line.member_id).filter((id): id is string => id !== null)
);

const memberWeeksById = computed(() => {
    const map = new Map<string, Record<string, PlanMemberWeek>>();
    for (const member of props.plan.members) {
        map.set(member.member_id, member.weeks);
    }
    return map;
});

const employmentById = computed(() => {
    const map = new Map<string, string>();
    for (const member of props.plan.members) {
        map.set(member.member_id, member.employment_type);
    }
    return map;
});

interface CellView {
    seconds: number;
    over: boolean;
    overWeek: string | null;
    overFirm: number;
    overCapacity: number;
    overLineSeconds: number;
    overNextSeconds: number;
    leave: boolean;
    title: string;
}

function describeWeek(week: string, load: PlanMemberWeek): string | null {
    const parts: string[] = [];
    if (load.leave_days > 0) {
        parts.push(`on leave ${load.leave_days} day${load.leave_days === 1 ? '' : 's'}`);
    }
    if (load.holiday_days > 0) {
        parts.push(`${load.holiday_days} public holiday${load.holiday_days === 1 ? '' : 's'}`);
    }
    if (load.capacity_seconds === 0 && load.leave_days === 0) {
        parts.push('not available');
    }
    if (parts.length === 0) return null;
    return `Week of ${dayjs(week).format('MMM D')}: ${parts.join(', ')} (capacity ${formatHours(load.capacity_seconds) || '0'} h)`;
}

const cellViews = computed<CellView[][]>(() =>
    lines.value.map((line) => {
        const weekMap = lineWeekMap(line);
        const memberWeeks = line.member_id ? memberWeeksById.value.get(line.member_id) : undefined;
        return props.periods.map((period) => {
            let seconds = 0;
            let over = false;
            let overWeek: string | null = null;
            let overFirm = 0;
            let overCapacity = 0;
            let overLineSeconds = 0;
            let overNextSeconds = 0;
            let leaveWeeks = 0;
            let knownWeeks = 0;
            const notes: string[] = [];
            for (const week of period.weeks) {
                const shown = displaySeconds(line, week, props.pending, weekMap);
                seconds += shown;
                const load = memberWeeks?.[week];
                if (!load) continue;
                knownWeeks++;
                if (isLeaveWeek(load)) leaveWeeks++;
                const note = describeWeek(week, load);
                if (note) notes.push(note);
                const firm = adjustedFirmSeconds(
                    load,
                    weekMap[week] ?? 0,
                    shown,
                    line.counts_as_tentative
                );
                if (!over && shown > 0 && isOverCapacity(load, firm)) {
                    over = true;
                    overWeek = week;
                    overFirm = firm;
                    overCapacity = load.capacity_seconds;
                    overLineSeconds = shown;
                    const nextWeek = dayjs(week).add(7, 'day').format('YYYY-MM-DD');
                    overNextSeconds = displaySeconds(line, nextWeek, props.pending, weekMap);
                }
            }
            const leave = knownWeeks > 0 && leaveWeeks === knownWeeks;
            if (over && overWeek) {
                notes.unshift(
                    `Over capacity in the week of ${dayjs(overWeek).format('MMM D')}: ${formatHours(overFirm)} h of ${formatHours(overCapacity) || '0'} h`
                );
            }
            return {
                seconds,
                over,
                overWeek,
                overFirm,
                overCapacity,
                overLineSeconds,
                overNextSeconds,
                leave,
                title: notes.join('\n'),
            };
        });
    })
);

const lineTotals = computed(() => lines.value.map((line) => displayTotal(line, props.pending)));
const periodTotals = computed(() =>
    props.periods.map((_, col) =>
        cellViews.value.reduce((sum, row) => sum + (row[col]?.seconds ?? 0), 0)
    )
);
const grandTotal = computed(() => lineTotals.value.reduce((sum, total) => sum + total, 0));
const billableTotal = computed(() =>
    lines.value.reduce((sum, line) => sum + (line.total_billable ?? 0), 0)
);
const costTotal = computed(() =>
    lines.value.reduce((sum, line) => sum + (line.total_cost ?? 0), 0)
);

function periodLabel(period: PlanPeriod): string {
    return props.mode === 'weeks'
        ? dayjs(period.key).format('MMM D')
        : dayjs(`${period.key}-01`).format('MMM YYYY');
}

function isCurrentPeriod(period: PlanPeriod): boolean {
    return period.weeks.includes(props.currentWeek);
}

// ---------------------------------------------------------------------------------------------
// Selection, focus and editing (spreadsheet model, like the Timesheet grid)
// ---------------------------------------------------------------------------------------------

const root = ref<HTMLElement | null>(null);
const anchor = ref<GridPosition | null>(null);
const active = ref<GridPosition | null>(null);
const dragging = ref(false);

interface EditState {
    row: number;
    col: number;
    text: string;
}
const editing = ref<EditState | null>(null);
const editInput = ref<HTMLInputElement | null>(null);
// The edit input lives inside v-for, so use a function ref (a string ref would collect an array).
function setEditInput(element: unknown) {
    editInput.value = (element as HTMLInputElement | null) ?? null;
}
let editDone = false;

const selection = computed(() => {
    if (!anchor.value || !active.value) return null;
    if (anchor.value.col === TOTAL_COL || active.value.col === TOTAL_COL) {
        return rangeOf(active.value, active.value);
    }
    return rangeOf(anchor.value, active.value);
});

function isSelected(row: number, col: number): boolean {
    return (
        !!selection.value &&
        rangeSize(selection.value) > 1 &&
        inRange(selection.value, { row, col })
    );
}

function isActive(row: number, col: number): boolean {
    return active.value?.row === row && active.value?.col === col;
}

function tabIndexFor(row: number, col: number): number {
    if (active.value) return isActive(row, col) ? 0 : -1;
    return row === 0 && col === 0 ? 0 : -1;
}

function focusCell(position: GridPosition) {
    nextTick(() => {
        const element = root.value?.querySelector<HTMLElement>(
            `[data-cell="${position.row}:${position.col}"]`
        );
        element?.focus();
    });
}

function select(position: GridPosition, extend: boolean) {
    if (!extend || !anchor.value) anchor.value = position;
    active.value = position;
}

function clamp(position: GridPosition): GridPosition {
    return {
        row: Math.max(0, Math.min(lines.value.length - 1, position.row)),
        col: Math.max(TOTAL_COL, Math.min(props.periods.length - 1, position.col)),
    };
}

function move(rowDelta: number, colDelta: number, extend: boolean) {
    const from = active.value ?? { row: 0, col: 0 };
    const to = clamp({ row: from.row + rowDelta, col: from.col + colDelta });
    select(to, extend);
    focusCell(to);
}

function onCellMouseDown(event: MouseEvent, row: number, col: number) {
    if (editing.value && editing.value.row === row && editing.value.col === col) return;
    if (editing.value) commitEdit();
    select({ row, col }, event.shiftKey);
    dragging.value = !event.shiftKey && col !== TOTAL_COL;
}

function onCellMouseEnter(row: number, col: number) {
    if (dragging.value && col !== TOTAL_COL) {
        active.value = { row, col };
    }
}

function stopDragging() {
    dragging.value = false;
}

onMounted(() => window.addEventListener('mouseup', stopDragging));
onBeforeUnmount(() => window.removeEventListener('mouseup', stopDragging));

function cellText(row: number, col: number): string {
    if (col === TOTAL_COL) return formatHours(lineTotals.value[row] ?? 0);
    return formatHours(cellViews.value[row]?.[col]?.seconds ?? 0);
}

function startEdit(row: number, col: number, text?: string) {
    if (props.readonly) return;
    editDone = false;
    editing.value = { row, col, text: text ?? cellText(row, col) };
    nextTick(() => {
        const input = editInput.value;
        if (!input) return;
        input.focus();
        if (text === undefined) input.select();
        else input.setSelectionRange(input.value.length, input.value.length);
    });
}

function cancelEdit() {
    if (!editing.value) return;
    editDone = true;
    const { row, col } = editing.value;
    editing.value = null;
    focusCell({ row, col });
}

/** Commits the edit. Returns false if the text isn't a duration (the edit stays open). */
function commitEdit(): boolean {
    if (!editing.value || editDone) return true;
    const { row, col, text } = editing.value;
    const seconds = parseHoursInput(text);
    editDone = true;
    editing.value = null;
    if (seconds === null) return false;
    const line = lines.value[row];
    if (!line) return true;
    if (col === TOTAL_COL) {
        if (seconds !== lineTotals.value[row]) emit('set-total', line, seconds);
        return true;
    }
    const range = selection.value;
    if (range && rangeSize(range) > 1 && inRange(range, { row, col })) {
        emit('edit', buildRangeFill(lineIds.value, props.periods, range, seconds), {
            label: `Filled ${rangeSize(range)} cells with ${formatHours(seconds) || '0'} h`,
            toast: true,
        });
        return true;
    }
    const period = props.periods[col];
    if (!period || seconds === (cellViews.value[row]?.[col]?.seconds ?? 0)) return true;
    emit('edit', periodCells(line.id, period, seconds), {
        label: `Changed ${lineName(line)} · ${periodLabel(period)}`,
        toast: props.mode === 'months',
    });
    return true;
}

function onEditKeydown(event: KeyboardEvent) {
    if (!editing.value) return;
    const { row, col } = editing.value;
    // The input sits inside the cell, so keys must not bubble to onCellKeydown: once the edit
    // is committed `editing` is null there and Enter/Tab would reopen the editor or move twice.
    if (event.key === 'Enter' || event.key === 'Tab' || event.key === 'Escape') {
        event.stopPropagation();
    }
    if (event.key === 'Enter') {
        event.preventDefault();
        commitEdit();
        move(event.shiftKey ? -1 : 1, 0, false);
        if (active.value?.row === row && active.value?.col === col) focusCell({ row, col });
    } else if (event.key === 'Tab') {
        event.preventDefault();
        commitEdit();
        active.value = { row, col };
        move(0, event.shiftKey ? -1 : 1, false);
    } else if (event.key === 'Escape') {
        event.preventDefault();
        cancelEdit();
    }
}

function onEditBlur() {
    commitEdit();
}

const EDIT_START = /^[0-9.,:hm]$/i;

function onCellKeydown(event: KeyboardEvent, row: number, col: number) {
    if (editing.value) return;
    const extend = event.shiftKey;
    switch (event.key) {
        case 'ArrowUp':
            event.preventDefault();
            return move(-1, 0, extend);
        case 'ArrowDown':
            event.preventDefault();
            return move(1, 0, extend);
        case 'ArrowLeft':
            event.preventDefault();
            return move(0, -1, extend);
        case 'ArrowRight':
            event.preventDefault();
            return move(0, 1, extend);
        case 'Tab': {
            const next = clamp({ row, col: col + (event.shiftKey ? -1 : 1) });
            if (next.col !== col) {
                event.preventDefault();
                select(next, false);
                focusCell(next);
            }
            return;
        }
        case 'Enter':
        case 'F2':
            event.preventDefault();
            return startEdit(row, col);
        case 'Delete':
        case 'Backspace': {
            if (props.readonly || col === TOTAL_COL) return;
            event.preventDefault();
            const range = selection.value ?? rangeOf({ row, col }, { row, col });
            emit('edit', buildRangeFill(lineIds.value, props.periods, range, 0), {
                label: `Cleared ${rangeSize(range)} cell${rangeSize(range) === 1 ? '' : 's'}`,
                toast: rangeSize(range) > 1,
            });
            return;
        }
        case 'Escape':
            anchor.value = active.value;
            return;
    }
    if (!event.ctrlKey && !event.metaKey && !event.altKey && EDIT_START.test(event.key)) {
        event.preventDefault();
        startEdit(row, col, event.key);
    }
}

function onCellDoubleClick(row: number, col: number) {
    startEdit(row, col);
}

function onCellFocus(row: number, col: number) {
    if (!active.value || active.value.row !== row || active.value.col !== col) {
        select({ row, col }, false);
    }
}

// Keep the selection inside the grid when lines or columns change.
watch([() => lines.value.length, () => props.periods.length], () => {
    if (lines.value.length === 0) {
        anchor.value = null;
        active.value = null;
        editing.value = null;
        return;
    }
    if (active.value) active.value = clamp(active.value);
    if (anchor.value) anchor.value = clamp(anchor.value);
});

// ---------------------------------------------------------------------------------------------
// Capacity fixes
// ---------------------------------------------------------------------------------------------

function moveExcess(line: PlanLine, view: CellView) {
    if (!view.overWeek) return;
    const cells = moveExcessCells(
        line.id,
        view.overWeek,
        view.overLineSeconds,
        view.overNextSeconds,
        view.overFirm,
        view.overCapacity
    );
    emit('edit', cells, {
        label: `Moved ${lineName(line)}'s excess to the next week`,
        toast: true,
    });
}

/** The Team view URL ("Find someone"), or null where the route is unknown (e.g. in unit tests). */
function teamUrl(query: Parameters<typeof findSomeoneQueryString>[0]): string | null {
    try {
        return route('resourcing') + findSomeoneQueryString(query);
    } catch {
        return null;
    }
}

function findSomeoneForOverCell(line: PlanLine, view: CellView): string | null {
    if (!view.overWeek) return null;
    return teamUrl({
        role: line.role_label ?? line.member_job_title,
        secondsPerWeek: Math.min(view.overLineSeconds, view.overFirm - view.overCapacity),
        from: view.overWeek,
        to: dayjs(view.overWeek).add(6, 'day').format('YYYY-MM-DD'),
    });
}

function findSomeoneForRole(line: PlanLine): string | null {
    return teamUrl(findSomeoneForLine(line, props.plan.project));
}

function excessHours(view: CellView): string {
    return formatHours(Math.min(view.overLineSeconds, view.overFirm - view.overCapacity));
}

const HATCH_STYLE = {
    backgroundImage:
        'repeating-linear-gradient(135deg, rgba(127,127,127,0.18) 0, rgba(127,127,127,0.18) 2px, transparent 2px, transparent 7px)',
};
const TENTATIVE_STYLE = {
    backgroundImage:
        'repeating-linear-gradient(45deg, rgba(127,127,127,0.10) 0, rgba(127,127,127,0.10) 3px, transparent 3px, transparent 8px)',
};

function cellClasses(row: number, col: number, view: CellView | undefined, line: PlanLine) {
    return [
        'relative h-10 min-w-[64px] px-1 text-center text-sm tabular-nums select-none outline-none',
        'border-t border-l border-default-background-separator',
        view && view.seconds > 0 ? 'bg-accent-300/10 text-text-primary' : 'text-text-tertiary',
        line.counts_as_tentative ? 'opacity-70 italic' : '',
        isSelected(row, col) ? '!bg-accent-300/30' : '',
        isActive(row, col) ? 'ring-2 ring-inset ring-accent-400' : '',
        view?.over && !isActive(row, col) ? 'ring-2 ring-inset ring-red-500' : '',
        props.readonly ? 'cursor-default' : 'cursor-cell',
    ];
}

function cellStyle(view: CellView | undefined, line: PlanLine) {
    if (view?.leave) return HATCH_STYLE;
    if (line.counts_as_tentative && view && view.seconds > 0) return TENTATIVE_STYLE;
    return undefined;
}

function chipFor(line: PlanLine): string | null {
    if (!line.member_id) return 'role';
    if (line.member_is_placeholder) return 'placeholder';
    const type = employmentById.value.get(line.member_id);
    if (type === 'freelance') return 'freelance';
    if (type === 'crew') return 'crew';
    return null;
}
</script>

<template>
    <div ref="root" class="flow-root max-w-[100vw] overflow-x-auto" data-testid="plan_grid">
        <table role="grid" class="min-w-full w-max border-collapse text-sm" aria-label="Plan">
            <thead>
                <tr class="bg-background dark:bg-secondary text-xs text-text-tertiary">
                    <th
                        scope="col"
                        class="sticky left-0 z-10 bg-background dark:bg-secondary min-w-[220px] pl-4 pr-3 py-2 text-left font-medium">
                        Person
                    </th>
                    <th scope="col" class="px-2 py-2 text-center font-medium min-w-[72px]">
                        Total h
                    </th>
                    <template v-if="showMoney">
                        <th scope="col" class="px-2 py-2 text-right font-medium min-w-[88px]">
                            Bill
                        </th>
                        <th scope="col" class="px-2 py-2 text-right font-medium min-w-[88px]">
                            Cost
                        </th>
                    </template>
                    <th
                        v-for="period in periods"
                        :key="period.key"
                        scope="col"
                        data-testid="plan_period_header"
                        class="px-2 py-2 text-center font-medium whitespace-nowrap"
                        :class="{ 'text-text-primary': isCurrentPeriod(period) }">
                        {{ periodLabel(period) }}
                    </th>
                    <th scope="col" class="w-10"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="(line, row) in lines"
                    :key="line.id"
                    data-testid="plan_line"
                    :data-line-id="line.id"
                    :data-line-name="lineName(line)"
                    class="group">
                    <th
                        scope="row"
                        class="sticky left-0 z-10 bg-default-background border-t border-default-background-separator pl-4 pr-3 py-1.5 text-left font-normal">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="font-medium text-text-primary truncate">{{
                                lineName(line)
                            }}</span>
                            <span
                                v-if="chipFor(line)"
                                class="shrink-0 rounded-full border border-dashed border-border-secondary px-1.5 text-[11px] leading-4 text-text-secondary"
                                >{{ chipFor(line) }}</span
                            >
                            <span
                                v-if="line.counts_as_tentative"
                                class="shrink-0 rounded-full bg-secondary px-1.5 text-[11px] leading-4 text-text-secondary"
                                >tentative</span
                            >
                            <span
                                v-if="line.note"
                                class="shrink-0 text-text-tertiary"
                                :title="line.note">
                                <ChatBubbleBottomCenterTextIcon class="w-3.5" />
                                <span class="sr-only">Note: {{ line.note }}</span>
                            </span>
                        </div>
                        <div class="text-xs text-text-tertiary truncate">
                            <template v-if="!line.member_id">
                                <button
                                    v-if="!readonly"
                                    type="button"
                                    class="text-accent-400 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring rounded"
                                    @click="emit('pick-person', line)">
                                    Pick a person →
                                </button>
                                <a
                                    v-if="!readonly && findSomeoneForRole(line)"
                                    :href="findSomeoneForRole(line)!"
                                    class="ml-2 text-text-secondary hover:text-text-primary hover:underline"
                                    >Find someone</a
                                >
                                <span v-else>Not assigned yet</span>
                            </template>
                            <template v-else>
                                {{ line.role_label ?? line.member_job_title ?? '' }}
                            </template>
                        </div>
                    </th>

                    <!-- Total -->
                    <td
                        role="gridcell"
                        :data-cell="`${row}:${TOTAL_COL}`"
                        data-testid="plan_line_total"
                        :tabindex="tabIndexFor(row, TOTAL_COL)"
                        :aria-label="`Total hours for ${lineName(line)}`"
                        class="relative h-10 min-w-[72px] px-1 text-center text-sm font-semibold tabular-nums outline-none border-t border-l border-default-background-separator"
                        :class="[
                            isActive(row, TOTAL_COL) ? 'ring-2 ring-inset ring-accent-400' : '',
                            readonly ? 'cursor-default' : 'cursor-cell',
                        ]"
                        @mousedown="onCellMouseDown($event, row, TOTAL_COL)"
                        @dblclick="onCellDoubleClick(row, TOTAL_COL)"
                        @focus="onCellFocus(row, TOTAL_COL)"
                        @keydown="onCellKeydown($event, row, TOTAL_COL)">
                        <input
                            v-if="editing && editing.row === row && editing.col === TOTAL_COL"
                            :ref="setEditInput"
                            v-model="editing.text"
                            data-testid="plan_cell_input"
                            class="absolute inset-0.5 w-[calc(100%-4px)] rounded bg-input-background text-center text-sm border-0 focus:ring-2 focus:ring-ring"
                            :aria-label="`Total hours for ${lineName(line)}`"
                            @keydown="onEditKeydown"
                            @blur="onEditBlur" />
                        <span v-else>{{ formatHours(lineTotals[row] ?? 0) || '0' }}</span>
                    </td>

                    <template v-if="showMoney">
                        <td
                            class="px-2 text-right text-sm tabular-nums text-text-secondary border-t border-l border-default-background-separator whitespace-nowrap">
                            {{
                                line.total_billable != null ? formatMoney(line.total_billable) : '–'
                            }}
                        </td>
                        <td
                            class="px-2 text-right text-sm tabular-nums text-text-secondary border-t border-l border-default-background-separator whitespace-nowrap">
                            {{ line.total_cost != null ? formatMoney(line.total_cost) : '–' }}
                        </td>
                    </template>

                    <!-- Periods -->
                    <td
                        v-for="(period, col) in periods"
                        :key="period.key"
                        role="gridcell"
                        :data-cell="`${row}:${col}`"
                        data-testid="plan_cell"
                        :data-period="period.key"
                        :data-over="cellViews[row]?.[col]?.over ? 'true' : undefined"
                        :data-leave="cellViews[row]?.[col]?.leave ? 'true' : undefined"
                        :tabindex="tabIndexFor(row, col)"
                        :aria-label="`${lineName(line)}, ${periodLabel(period)}`"
                        :aria-selected="isSelected(row, col) || isActive(row, col)"
                        :title="cellViews[row]?.[col]?.title || undefined"
                        :class="cellClasses(row, col, cellViews[row]?.[col], line)"
                        :style="cellStyle(cellViews[row]?.[col], line)"
                        @mousedown="onCellMouseDown($event, row, col)"
                        @mouseenter="onCellMouseEnter(row, col)"
                        @dblclick="onCellDoubleClick(row, col)"
                        @focus="onCellFocus(row, col)"
                        @keydown="onCellKeydown($event, row, col)">
                        <input
                            v-if="editing && editing.row === row && editing.col === col"
                            :ref="setEditInput"
                            v-model="editing.text"
                            data-testid="plan_cell_input"
                            class="absolute inset-0.5 w-[calc(100%-4px)] rounded bg-input-background text-center text-sm border-0 focus:ring-2 focus:ring-ring not-italic"
                            :aria-label="`${lineName(line)}, ${periodLabel(period)}`"
                            @keydown="onEditKeydown"
                            @blur="onEditBlur" />
                        <span v-else>{{ formatHours(cellViews[row]?.[col]?.seconds ?? 0) }}</span>
                        <span v-if="cellViews[row]?.[col]?.leave" class="sr-only">{{
                            cellViews[row]?.[col]?.title
                        }}</span>

                        <Popover v-if="cellViews[row]?.[col]?.over && !readonly">
                            <PopoverTrigger as-child>
                                <button
                                    type="button"
                                    class="absolute top-0.5 right-0.5 rounded-full text-red-500 hover:bg-red-500/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    :aria-label="`Over capacity: fixes for ${lineName(line)}, ${periodLabel(period)}`"
                                    @mousedown.stop
                                    @keydown.stop>
                                    <ExclamationTriangleIcon class="w-3 h-3" />
                                </button>
                            </PopoverTrigger>
                            <PopoverContent class="w-72 p-3 space-y-2 text-sm" align="start">
                                <p class="font-semibold text-text-primary">
                                    {{ lineName(line) }} · week of
                                    {{ dayjs(cellViews[row]![col]!.overWeek!).format('MMM D') }}
                                </p>
                                <p class="text-text-secondary">
                                    {{ formatHours(cellViews[row]![col]!.overLineSeconds) }} h here,
                                    <b
                                        >{{ formatHours(cellViews[row]![col]!.overFirm) }} of
                                        {{ formatHours(cellViews[row]![col]!.overCapacity) || '0' }}
                                        h</b
                                    >
                                    across all projects.
                                </p>
                                <div class="flex flex-wrap gap-2 pt-1">
                                    <button
                                        type="button"
                                        class="rounded-md border border-input-border px-2 py-1 text-xs font-medium hover:bg-card-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                        @click="moveExcess(line, cellViews[row]![col]!)">
                                        Move excess ({{ excessHours(cellViews[row]![col]!) }} h) to
                                        next week
                                    </button>
                                    <a
                                        v-if="findSomeoneForOverCell(line, cellViews[row]![col]!)"
                                        :href="findSomeoneForOverCell(line, cellViews[row]![col]!)!"
                                        class="rounded-md border border-input-border px-2 py-1 text-xs font-medium hover:bg-card-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                        Find someone
                                    </a>
                                </div>
                            </PopoverContent>
                        </Popover>
                    </td>

                    <td
                        class="border-t border-l border-default-background-separator px-1 text-center">
                        <PlanRowMenu
                            v-if="!readonly"
                            :line="line"
                            :planned-member-ids="plannedMemberIds"
                            @action="(action) => emit('row-action', line, action)" />
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr
                    class="bg-background dark:bg-secondary text-xs font-medium text-text-secondary"
                    data-testid="plan_footer">
                    <th
                        scope="row"
                        class="sticky left-0 z-10 bg-background dark:bg-secondary border-t border-default-background-separator pl-4 pr-3 py-2 text-left font-medium">
                        Total · {{ lines.length }} line{{ lines.length === 1 ? '' : 's' }}
                    </th>
                    <td
                        class="border-t border-l border-default-background-separator px-2 text-center font-semibold text-text-primary tabular-nums"
                        data-testid="plan_grand_total">
                        {{ formatHours(grandTotal) || '0' }}
                    </td>
                    <template v-if="showMoney">
                        <td
                            class="border-t border-l border-default-background-separator px-2 text-right tabular-nums whitespace-nowrap">
                            {{ formatMoney(billableTotal) }}
                        </td>
                        <td
                            class="border-t border-l border-default-background-separator px-2 text-right tabular-nums whitespace-nowrap">
                            {{ formatMoney(costTotal) }}
                        </td>
                    </template>
                    <td
                        v-for="(period, col) in periods"
                        :key="period.key"
                        data-testid="plan_period_total"
                        class="border-t border-l border-default-background-separator px-2 py-2 text-center tabular-nums">
                        {{ formatHours(periodTotals[col] ?? 0) }}
                    </td>
                    <td class="border-t border-l border-default-background-separator"></td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
