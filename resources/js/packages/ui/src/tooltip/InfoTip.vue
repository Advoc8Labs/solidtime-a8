<script setup lang="ts">
/**
 * A8: a small "i" next to a heading, column or field that explains it. Opens on hover, on keyboard
 * focus and on tap (tooltips alone don't open on touch screens). The text is also the button's
 * accessible description, so screen readers get it without opening anything.
 */
import { ref } from 'vue';
import { InformationCircleIcon } from '@heroicons/vue/16/solid';
import Tooltip from './Tooltip.vue';
import TooltipContent from './TooltipContent.vue';
import TooltipProvider from './TooltipProvider.vue';
import TooltipTrigger from './TooltipTrigger.vue';

const props = withDefaults(
    defineProps<{
        /** What is being explained, for the button's name: "About Team utilization". */
        label: string;
        text?: string | null;
        side?: 'top' | 'right' | 'bottom' | 'left';
    }>(),
    { text: null, side: 'top' }
);

const open = ref(false);
</script>

<template>
    <TooltipProvider :delay-duration="150">
        <Tooltip v-model:open="open" disable-closing-trigger>
            <TooltipTrigger as-child>
                <button
                    type="button"
                    :aria-label="`About ${props.label}`"
                    :aria-description="props.text ?? undefined"
                    data-testid="info_tip"
                    class="inline-flex shrink-0 items-center justify-center rounded-full align-middle text-icon-default hover:text-icon-active focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    @click.stop.prevent="open = !open">
                    <InformationCircleIcon class="h-3.5 w-3.5" aria-hidden="true" />
                </button>
            </TooltipTrigger>
            <TooltipContent :side="props.side" class="max-w-xs whitespace-normal leading-snug">
                <slot>{{ props.text }}</slot>
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
</template>
