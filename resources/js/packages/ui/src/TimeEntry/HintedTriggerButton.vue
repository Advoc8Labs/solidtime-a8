<script setup lang="ts">
/**
 * A8: an icon button with a Hint that can sit inside a popover or dropdown trigger slot (as-child).
 * The trigger's props (click handler, aria-expanded, data-state) land on the button, not on the
 * tooltip wrapper, and the label is both the accessible name and the hint.
 */
import Hint from '../tooltip/Hint.vue';

defineOptions({ inheritAttrs: false });

defineProps<{
    label: string;
}>();
</script>

<template>
    <Hint :text="label">
        <button type="button" v-bind="$attrs" :aria-label="label">
            <slot />
        </button>
    </Hint>
</template>
