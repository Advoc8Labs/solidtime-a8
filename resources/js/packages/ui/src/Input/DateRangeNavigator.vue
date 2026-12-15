<script setup lang="ts">
import { ChevronLeft, ChevronRight, CalendarIcon } from '@lucide/vue';
import { Button } from '../Buttons';
import Hint from '../tooltip/Hint.vue';

withDefaults(
    defineProps<{
        label: string;
        secondaryLabel?: string;
        previousDisabled?: boolean;
        nextDisabled?: boolean;
        previousTestId?: string;
        triggerTestId?: string;
        nextTestId?: string;
        triggerAriaLabel?: string;
        /** A8: hints for the arrows and the label, e.g. "Previous week" and "Go to this week" */
        previousHint?: string | null;
        nextHint?: string | null;
        triggerHint?: string | null;
    }>(),
    {
        secondaryLabel: undefined,
        previousTestId: undefined,
        triggerTestId: undefined,
        nextTestId: undefined,
        triggerAriaLabel: undefined,
        previousHint: null,
        nextHint: null,
        triggerHint: null,
    }
);

const emit = defineEmits<{
    previous: [];
    next: [];
    select: [];
}>();

const triggerClass =
    'h-8 w-[13.5rem] justify-center rounded-none border-l border-r border-border-secondary px-2.5 text-text-primary tabular-nums hover:bg-card-background-active';
</script>

<template>
    <div
        class="tabular-nums inline-flex items-stretch overflow-hidden rounded-md border border-input bg-card-background shadow-xs dark:bg-transparent"
        role="group"
        aria-label="Date range navigation">
        <Hint :text="previousHint">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="h-8 w-8 shrink-0 rounded-none hover:bg-card-background-active"
                aria-label="Previous"
                :aria-description="previousHint ?? undefined"
                :disabled="previousDisabled"
                :data-testid="previousTestId"
                @click="emit('previous')">
                <ChevronLeft class="h-4 w-4" />
            </Button>
        </Hint>

        <slot name="trigger" :trigger-class="triggerClass">
            <Hint :text="triggerHint">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    :class="triggerClass"
                    :aria-label="triggerAriaLabel"
                    :aria-description="triggerHint ?? undefined"
                    :data-testid="triggerTestId"
                    @click="emit('select')">
                    <CalendarIcon class="h-4 w-4 shrink-0 text-icon-default" />
                    <span class="min-w-0 truncate">{{ label }}</span>
                    <span v-if="secondaryLabel" class="shrink-0 text-text-tertiary">
                        &middot; {{ secondaryLabel }}
                    </span>
                </Button>
            </Hint>
        </slot>

        <Hint :text="nextHint">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="h-8 w-8 shrink-0 rounded-none hover:bg-card-background-active"
                aria-label="Next"
                :aria-description="nextHint ?? undefined"
                :disabled="nextDisabled"
                :data-testid="nextTestId"
                @click="emit('next')">
                <ChevronRight class="h-4 w-4" />
            </Button>
        </Hint>
    </div>
</template>
