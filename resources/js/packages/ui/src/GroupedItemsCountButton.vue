<script setup lang="ts">
import { twMerge } from 'tailwind-merge';
import { computed } from 'vue';
import Hint from './tooltip/Hint.vue';

// A8: the root is the tooltip, so classes and attributes go to the button itself
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        expanded?: boolean;
        size?: string;
        /**
         * Test ID used for Playwright/E2E tests.
         */
        testId?: string;
        /**
         * A8: what the button shows or hides, e.g. "3 similar entries: show". Accessible name and
         * tooltip, since the button only shows a number.
         */
        label?: string | null;
    }>(),
    {
        expanded: false,
        size: 'w-7 h-7',
        testId: 'grouped_items_count_button',
        label: null,
    }
);

const accessibleLabel = computed(
    () => props.label ?? (props.expanded ? 'Hide grouped items' : 'Show grouped items')
);

const expandedStatusClasses = computed(() => {
    if (props.expanded) {
        return 'border-card-border border bg-quaternary text-text-primary';
    }
    return 'border-card-border bg-secondary border hover:bg-tertiary hover:text-text-primary transition text-text-secondary';
});
</script>

<template>
    <Hint :text="accessibleLabel">
        <button
            type="button"
            v-bind="$attrs"
            :data-testid="props.testId"
            :aria-label="accessibleLabel"
            :aria-expanded="props.expanded"
            :class="
                twMerge(
                    'font-medium text-base rounded flex items-center transition justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:border-transparent',
                    expandedStatusClasses,
                    props.size
                )
            ">
            <slot></slot>
        </button>
    </Hint>
</template>

<style scoped></style>
