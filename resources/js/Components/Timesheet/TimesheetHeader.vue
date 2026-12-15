<script setup lang="ts">
import { ChevronLeft, ChevronRight, CalendarIcon } from '@lucide/vue';
import { Button, IconButton } from '@/packages/ui/src/Buttons';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';

const props = defineProps<{
    weekNumber: number;
    rangeLabel: string;
    weekTotalFormatted: string;
}>();

defineEmits<{
    (e: 'previous'): void;
    (e: 'next'): void;
    (e: 'current'): void;
}>();
</script>

<template>
    <div class="flex flex-wrap items-center justify-between gap-4 mb-4 px-2 sm:px-4 lg:px-6">
        <!-- Left: Week navigation. A8: same look as DateRangeNavigator, but every control
             says what it does (the date label is the only way back to this week). -->
        <div
            class="tabular-nums inline-flex items-stretch overflow-hidden rounded-md border border-input bg-card-background shadow-xs dark:bg-transparent"
            role="group"
            aria-label="Week navigation">
            <IconButton
                label="Previous week"
                class="h-8 w-8 shrink-0 rounded-none hover:bg-card-background-active"
                data-testid="timesheet_prev_week"
                @click="$emit('previous')">
                <ChevronLeft class="h-4 w-4" />
            </IconButton>
            <Hint text="Go to this week">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="h-8 w-[13.5rem] justify-center rounded-none border-l border-r border-border-secondary px-2.5 text-text-primary tabular-nums hover:bg-card-background-active"
                    :aria-label="`${props.rangeLabel}, week ${props.weekNumber}. Go to this week`"
                    data-testid="timesheet_week_display"
                    @click="$emit('current')">
                    <CalendarIcon class="h-4 w-4 shrink-0 text-icon-default" />
                    <span class="min-w-0 truncate">{{ props.rangeLabel }}</span>
                    <span class="shrink-0 text-text-tertiary">
                        &middot; W{{ props.weekNumber }}
                    </span>
                </Button>
            </Hint>
            <IconButton
                label="Next week"
                class="h-8 w-8 shrink-0 rounded-none hover:bg-card-background-active"
                data-testid="timesheet_next_week"
                @click="$emit('next')">
                <ChevronRight class="h-4 w-4" />
            </IconButton>
        </div>

        <!-- Right: Week total -->
        <div class="flex flex-wrap items-center gap-2.5">
            <!-- Fork: timesheet submission -->
            <slot name="actions" />
            <span class="text-xs text-text-tertiary uppercase tracking-wider">Week Total</span>
            <span
                data-testid="timesheet_grand_total"
                class="text-sm font-semibold text-text-primary">
                {{ weekTotalFormatted }}
            </span>
        </div>
    </div>
</template>
