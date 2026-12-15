<script setup lang="ts">
import { computed, ref } from 'vue';
import { CheckIcon } from '@heroicons/vue/16/solid';
import DurationSecondsInput from '@/packages/ui/src/Input/DurationSecondsInput.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/packages/ui/src/tooltip';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import type { TimesheetCell } from '@/utils/useTimesheetGrid';
import type { CellSaveStatus } from '@/utils/timesheet/useTimesheetCellMutations';
import {
    CELL_ENTRY_HINT,
    cellAriaLabel,
    markCellEntryHintSeen,
    shouldShowCellEntryHint,
} from '@/utils/timesheet/timesheetHints';

const props = defineProps<{
    cell?: TimesheetCell;
    dayIndex: number;
    date: string;
    isToday: boolean;
    hasRunningEntry: boolean;
    // A8: the row's name ("Website · Design", "Break") for the cell's accessible name
    rowLabel?: string;
    readonly?: boolean;
    // Fork: why the cell is read-only when it is not a running entry, e.g. a submitted day
    readonlyReason?: string;
    saveStatus?: CellSaveStatus;
    pendingSeconds?: number;
}>();

const emit = defineEmits<{
    update: [newSeconds: number];
}>();

// Show the optimistic value while saving; `??` (not `||`) so a pending 0 (delete) wins.
const displaySeconds = computed(() => props.pendingSeconds ?? props.cell?.totalSeconds ?? 0);
const isSaving = computed(() => props.saveStatus === 'saving');

// A8: placeholder "-" is not a name; screen readers hear "Hours for Website on Mon 3"
const ariaLabel = computed(() => cellAriaLabel(props.rowLabel ?? 'No Project', props.date));

// A cell is non-editable while its entry is running or when the row itself is
// read-only (e.g. a leftover break row after breaks were disabled). Both render
// the same disabled input, differing only in the tooltip explanation.
const isReadonly = computed(() => props.hasRunningEntry || props.readonly === true);
const readonlyTooltip = computed(() =>
    props.hasRunningEntry
        ? 'Stop the running time entry to edit the timesheet'
        : (props.readonlyReason ?? 'Breaks are disabled for this organization')
);

// A8: the first cell focused in a session explains how typing works, then never again
const showEntryHint = ref(false);
function onCellFocus() {
    if (shouldShowCellEntryHint()) {
        markCellEntryHintSeen();
        showEntryHint.value = true;
    }
}
function closeEntryHint() {
    showEntryHint.value = false;
}

// Swap the border color (don't layer) to avoid same-specificity fights.
const inputClass = computed(() => {
    const border = props.saveStatus === 'error' ? 'border-red-500/70' : 'border-input-border';
    return [
        'w-full max-w-[80px] min-w-0 mx-auto px-1 text-center font-medium',
        'bg-transparent text-text-primary placeholder:text-text-quaternary',
        'rounded-lg border shadow-none',
        border,
        'hover:bg-card-background',
        'focus-visible:bg-tertiary focus-visible:border-transparent',
        'focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
        'disabled:cursor-wait disabled:opacity-70',
    ].join(' ');
});
</script>

<template>
    <div
        data-testid="timesheet_cell"
        class="flex min-w-0 items-center justify-center border-t border-default-background-separator px-1"
        :class="{ 'bg-default-background': isToday }">
        <!-- A8: focusable so keyboard users can read why the cell is locked -->
        <Hint v-if="isReadonly" :text="readonlyTooltip" :delay="100">
            <span
                tabindex="0"
                data-testid="timesheet_cell_readonly"
                class="block w-full max-w-[80px] cursor-not-allowed rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <DurationSecondsInput
                    :model-value="cell?.totalSeconds ?? 0"
                    :aria-label="ariaLabel"
                    disabled
                    default-unit="hours"
                    placeholder="-"
                    size="sm"
                    input-class="w-full max-w-[80px] min-w-0 mx-auto px-1 text-center font-medium
                                bg-transparent text-text-primary placeholder:text-text-quaternary
                                rounded-lg border border-input-border shadow-none
                                pointer-events-none
                                disabled:opacity-50 disabled:cursor-not-allowed" />
            </span>
        </Hint>
        <template v-else>
            <span class="relative inline-flex w-full max-w-[80px] items-center">
                <TooltipProvider>
                    <!-- Controlled: hover does not open it, and it stays while typing until blur -->
                    <Tooltip :open="showEntryHint">
                        <TooltipTrigger as-child>
                            <DurationSecondsInput
                                :model-value="displaySeconds"
                                :aria-label="ariaLabel"
                                default-unit="hours"
                                placeholder="-"
                                size="sm"
                                :disabled="isSaving"
                                :input-class="inputClass"
                                @focus="onCellFocus"
                                @blur="closeEntryHint"
                                @commit="(seconds) => emit('update', seconds ?? 0)" />
                        </TooltipTrigger>
                        <TooltipContent
                            side="bottom"
                            data-testid="timesheet_cell_entry_hint"
                            class="max-w-xs whitespace-normal leading-snug">
                            {{ CELL_ENTRY_HINT }}
                        </TooltipContent>
                    </Tooltip>
                </TooltipProvider>
                <span
                    v-if="saveStatus === 'saving' || saveStatus === 'saved'"
                    class="pointer-events-none absolute left-full top-1/2 ml-0.5 flex -translate-y-1/2 items-center"
                    :aria-label="saveStatus === 'saving' ? 'Saving' : 'Saved'">
                    <LoadingSpinner
                        v-if="saveStatus === 'saving'"
                        class="h-3 w-3 m-0 text-text-tertiary" />
                    <CheckIcon v-else class="h-3 w-3 text-text-tertiary" />
                </span>
            </span>
        </template>
    </div>
</template>
