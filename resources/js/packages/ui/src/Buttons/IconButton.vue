<script setup lang="ts">
/**
 * A8: an icon-only button that can't ship without a label. The label is the accessible name and the
 * tooltip, and a keyboard shortcut, when given, is shown after it ("Search (Ctrl+K)").
 */
import { computed, type HTMLAttributes } from 'vue';
import Button from './Button.vue';
import type { ButtonVariants } from '.';
import Hint from '../tooltip/Hint.vue';

// Hint renders no root element, so listeners and attributes (@click, data-testid) go on the button itself.
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        label: string;
        shortcut?: string | null;
        variant?: ButtonVariants['variant'];
        size?: ButtonVariants['size'];
        side?: 'top' | 'right' | 'bottom' | 'left';
        class?: HTMLAttributes['class'];
        disabled?: boolean;
        /** Shown instead of the label while disabled, to say why. */
        disabledReason?: string | null;
    }>(),
    {
        shortcut: null,
        variant: 'ghost',
        size: 'icon',
        side: 'top',
        class: undefined,
        disabled: false,
        disabledReason: null,
    }
);

const hint = computed(() => {
    if (props.disabled && props.disabledReason) {
        return props.disabledReason;
    }
    return props.shortcut ? `${props.label} (${props.shortcut})` : props.label;
});
</script>

<template>
    <Hint :text="hint" :side="props.side" :focusable="props.disabled">
        <Button
            v-bind="$attrs"
            type="button"
            :variant="props.variant"
            :size="props.size"
            :class="props.class"
            :disabled="props.disabled"
            :aria-label="props.label"
            :aria-keyshortcuts="props.shortcut ?? undefined">
            <slot />
        </Button>
    </Hint>
</template>
