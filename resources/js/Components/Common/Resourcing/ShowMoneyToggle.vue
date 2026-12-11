<script setup lang="ts">
/** The "Show $" checkbox of the Plan and Tracking tabs. Render it only with `resourcing:view-costs`. */
const model = defineModel<boolean>({ required: true });

withDefaults(defineProps<{ testId?: string }>(), { testId: 'plan_show_money' });
</script>

<template>
    <label class="flex items-center gap-1.5 text-xs text-text-secondary">
        <input
            v-model="model"
            type="checkbox"
            class="rounded border-input-border"
            :data-testid="testId" />
        Show $
    </label>
</template>
