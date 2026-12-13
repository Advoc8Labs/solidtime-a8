<script setup lang="ts">
import { computed, ref } from 'vue';
import { DocumentDuplicateIcon, PlusIcon, TableCellsIcon } from '@heroicons/vue/20/solid';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import type { ProjectPlan } from '@/packages/api/src';
import PlanImportModal from './PlanImportModal.vue';
import PlanCopyModal from './PlanCopyModal.vue';

const props = defineProps<{
    plan: ProjectPlan;
    canPlan: boolean;
}>();

const emit = defineEmits<{
    'add-person': [];
}>();

const showImport = ref(false);
const showCopy = ref(false);

const statusText = computed(() => {
    switch (props.plan.project.plan_status) {
        case 'estimate':
            return 'Status: Estimate. Hours you add here show as tentative until the plan is approved.';
        case 'approved':
            return 'Status: Approved.';
        default:
            return 'Add the people (or roles) who will work on this project and their hours per week.';
    }
});
</script>

<template>
    <div
        class="rounded-lg border border-dashed border-card-border bg-card-background px-6 py-8 flex flex-col items-center gap-5"
        data-testid="plan_empty_state">
        <div class="text-center">
            <h3 class="text-base font-semibold text-text-primary">
                Plan who works on {{ plan.project.name }}
            </h3>
            <p class="mt-1 text-sm text-text-secondary">
                <template v-if="canPlan">{{ statusText }}</template>
                <template v-else>Nobody is planned on this project yet.</template>
            </p>
        </div>
        <div v-if="canPlan" class="grid w-full gap-3 sm:grid-cols-3">
            <div
                class="flex flex-col gap-2 rounded-lg border border-card-border bg-default-background p-4">
                <div class="text-sm font-semibold text-text-primary">Import estimate sheet</div>
                <p class="flex-1 text-xs text-text-secondary">
                    Roles and hours come across from the estimate; you match people after.
                </p>
                <SecondaryButton
                    class="self-start"
                    :icon="TableCellsIcon"
                    data-testid="plan_empty_import"
                    @click="showImport = true">
                    Import estimate
                </SecondaryButton>
            </div>
            <div
                class="flex flex-col gap-2 rounded-lg border border-card-border bg-default-background p-4">
                <div class="text-sm font-semibold text-text-primary">Copy from a past project</div>
                <p class="flex-1 text-xs text-text-secondary">
                    Same people and shape, fitted to these dates. Edit from there.
                </p>
                <SecondaryButton
                    class="self-start"
                    :icon="DocumentDuplicateIcon"
                    data-testid="plan_empty_copy"
                    @click="showCopy = true">
                    Copy a plan
                </SecondaryButton>
            </div>
            <div
                class="flex flex-col gap-2 rounded-lg border border-card-border bg-default-background p-4">
                <div class="text-sm font-semibold text-text-primary">Add people</div>
                <p class="flex-1 text-xs text-text-secondary">
                    Start blank: add a person or role and type their total hours.
                </p>
                <PrimaryButton class="self-start" :icon="PlusIcon" @click="emit('add-person')">
                    Add person
                </PrimaryButton>
            </div>
        </div>
        <template v-if="canPlan">
            <PlanImportModal v-model:show="showImport" :project="plan.project" :has-lines="false" />
            <PlanCopyModal v-model:show="showCopy" :project="plan.project" :has-lines="false" />
        </template>
    </div>
</template>
