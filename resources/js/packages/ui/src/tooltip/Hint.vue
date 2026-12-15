<script setup lang="ts">
/**
 * A8: the one way to put a tooltip on something. Wraps its default slot as the trigger, so the hint
 * shows on hover and on keyboard focus (native title="" does neither reliably and never on touch).
 * The trigger must be focusable: pass a button or input, or set `focusable` to wrap a plain element
 * (for example a disabled button, which can't take focus) in a focusable span.
 */
import Tooltip from './Tooltip.vue';
import TooltipContent from './TooltipContent.vue';
import TooltipProvider from './TooltipProvider.vue';
import TooltipTrigger from './TooltipTrigger.vue';

const props = withDefaults(
    defineProps<{
        text?: string | null;
        side?: 'top' | 'right' | 'bottom' | 'left';
        focusable?: boolean;
        delay?: number;
    }>(),
    { text: null, side: 'top', focusable: false, delay: 300 }
);
</script>

<template>
    <TooltipProvider :delay-duration="props.delay">
        <Tooltip>
            <TooltipTrigger as-child>
                <span
                    v-if="props.focusable"
                    tabindex="0"
                    class="inline-flex rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <slot />
                </span>
                <slot v-else />
            </TooltipTrigger>
            <TooltipContent
                v-if="props.text || $slots.content"
                :side="props.side"
                class="max-w-xs whitespace-normal leading-snug">
                <slot name="content">{{ props.text }}</slot>
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
</template>
