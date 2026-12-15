<script setup lang="ts">
/**
 * A8: a billable rate change applies to new time. This checkbox (off by default) asks to also re-price the
 * existing billable time entries that use the rate (update_existing_time_entries in the API).
 */
import { Field, FieldContent, FieldDescription, FieldLabel } from './field';
import Checkbox from './Input/Checkbox.vue';

withDefaults(defineProps<{ id?: string }>(), { id: 'reprice_existing_time_entries' });

const reprice = defineModel<boolean>({ default: false });
</script>

<template>
    <Field orientation="horizontal">
        <Checkbox :id="id" v-model:checked="reprice" data-testid="reprice_existing_time_entries" />
        <FieldContent>
            <FieldLabel :for="id">Also re-price existing billable time entries</FieldLabel>
            <FieldDescription>
                Changes the amount on every existing billable entry that uses this rate, including
                approved timesheets and past reports. This can't be undone.
            </FieldDescription>
        </FieldContent>
    </Field>
</template>
