<script setup lang="ts">
import { Field, FieldContent, FieldDescription, FieldLabel } from './field';
import Checkbox from './Input/Checkbox.vue';

// "Internal" flag of projects and tasks: internal time never counts as billable utilization
withDefaults(
    defineProps<{
        id: string;
        label?: string;
        description?: string;
    }>(),
    {
        label: 'Internal work',
        description: 'Pitches, admin, training — not counted as client work in utilization.',
    }
);

const isInternal = defineModel<boolean>({ default: false });
</script>

<template>
    <Field orientation="horizontal">
        <Checkbox :id="id" v-model:checked="isInternal" />
        <FieldContent>
            <FieldLabel :for="id">{{ label }}</FieldLabel>
            <FieldDescription>{{ description }}</FieldDescription>
        </FieldContent>
    </Field>
</template>
