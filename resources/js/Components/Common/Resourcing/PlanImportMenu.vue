<script setup lang="ts">
import { ref } from 'vue';
import {
    DocumentDuplicateIcon,
    EllipsisHorizontalIcon,
    TableCellsIcon,
} from '@heroicons/vue/20/solid';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/packages/ui/src';
import type { ProjectPlan } from '@/packages/api/src';
import PlanImportModal from './PlanImportModal.vue';
import PlanCopyModal from './PlanCopyModal.vue';

/** Overflow menu of the Plan toolbar: import the estimate sheet or copy a plan into a plan that has lines. */
defineProps<{
    plan: ProjectPlan;
}>();

const showImport = ref(false);
const showCopy = ref(false);
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <button
                type="button"
                class="rounded-md border border-input-border p-1.5 text-text-secondary hover:bg-card-background hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                aria-label="More plan actions"
                data-testid="plan_more_menu">
                <EllipsisHorizontalIcon class="w-4" />
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                data-testid="plan_menu_import"
                @click="showImport = true">
                <TableCellsIcon class="w-4 text-text-tertiary" />
                Import estimate sheet…
            </DropdownMenuItem>
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                data-testid="plan_menu_copy"
                @click="showCopy = true">
                <DocumentDuplicateIcon class="w-4 text-text-tertiary" />
                Copy from a project…
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
    <PlanImportModal v-model:show="showImport" :project="plan.project" :has-lines="true" />
    <PlanCopyModal v-model:show="showCopy" :project="plan.project" :has-lines="true" />
</template>
