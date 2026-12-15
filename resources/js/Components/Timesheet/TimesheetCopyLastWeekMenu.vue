<script setup lang="ts">
/**
 * A8: the "Copy last week" menu, shared by the footer and the empty-week prompt. Each option says
 * what it will do, because the time variant creates real entries.
 */
import { Button } from '@/packages/ui/src/Buttons';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/packages/ui/src/dropdown-menu';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { ChevronDownIcon, ClockIcon, ListBulletIcon } from '@heroicons/vue/20/solid';

withDefaults(
    defineProps<{
        busy: boolean;
        variant?: 'ghost' | 'outline';
    }>(),
    { variant: 'ghost' }
);

defineEmits<{
    (e: 'copy-rows'): void;
    (e: 'copy-with-time'): void;
}>();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button :variant="variant" size="sm" :disabled="busy">
                <LoadingSpinner v-if="busy" class="h-3.5 w-3.5 m-0" />
                Copy last week
                <ChevronDownIcon v-if="!busy" class="h-3.5 w-3.5 ml-1 text-icon-default" />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" class="w-[300px]">
            <DropdownMenuItem
                class="flex items-start gap-3 cursor-pointer"
                @click="$emit('copy-rows')">
                <ListBulletIcon class="mt-0.5 w-5 shrink-0 text-icon-default" />
                <span class="flex flex-col">
                    <span>Copy rows only</span>
                    <span class="text-xs text-text-tertiary">
                        Adds last week's projects as empty rows.
                    </span>
                </span>
            </DropdownMenuItem>
            <DropdownMenuItem
                class="flex items-start gap-3 cursor-pointer"
                @click="$emit('copy-with-time')">
                <ClockIcon class="mt-0.5 w-5 shrink-0 text-icon-default" />
                <span class="flex flex-col">
                    <span>Copy rows and time entries</span>
                    <span class="text-xs text-text-tertiary">
                        Adds last week's entries to the same weekdays, at the same times where free,
                        otherwise in the next free gap. You can undo it.
                    </span>
                </span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
