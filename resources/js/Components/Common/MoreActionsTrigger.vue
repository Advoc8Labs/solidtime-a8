<script setup lang="ts">
/**
 * A8: the "…" button of a table row, used inside a DropdownMenu. Faint until the row is hovered, but fully
 * visible on keyboard focus and on touch screens (which have no hover), with a hint that names the shortcut.
 */
import { DropdownMenuTrigger } from '@/packages/ui/src';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';

const HINT = 'More actions (or right-click the row)';

defineProps<{
    /** Accessible name, e.g. "Actions for Project Website" */
    label: string;
}>();
</script>

<template>
    <!-- The hint sits inside the trigger: wrapped around it, the menu would anchor to the tooltip and open off-screen -->
    <DropdownMenuTrigger as-child>
        <button
            type="button"
            class="focus-visible:outline-none focus-visible:bg-card-background rounded-full focus-visible:ring-2 focus-visible:ring-ring focus-visible:opacity-100 hover:bg-card-background group-hover:opacity-100 opacity-20 data-[state=open]:opacity-100 [@media(hover:none)]:opacity-100 transition-opacity text-text-secondary"
            :aria-label="label"
            :aria-description="HINT">
            <Hint :text="HINT">
                <svg
                    class="h-8 w-8 p-1 rounded-full"
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                    xmlns="http://www.w3.org/2000/svg">
                    <path
                        fill="none"
                        stroke="currentColor"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        stroke-width="1.5"
                        d="M12 5.92A.96.96 0 1 0 12 4a.96.96 0 0 0 0 1.92m0 7.04a.96.96 0 1 0 0-1.92a.96.96 0 0 0 0 1.92M12 20a.96.96 0 1 0 0-1.92a.96.96 0 0 0 0 1.92" />
                </svg>
            </Hint>
        </button>
    </DropdownMenuTrigger>
</template>
