<script setup lang="ts">
import FormSection from '@/Components/FormSection.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { onMounted, ref } from 'vue';
import { Field, FieldContent, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import { Checkbox } from '@/packages/ui/src';
import type { UpdateOrganizationBody } from '@/packages/api/src';
import { useOrganizationStore } from '@/utils/useOrganization';
import { storeToRefs } from 'pinia';
import { useMutation, useQueryClient } from '@tanstack/vue-query';

const store = useOrganizationStore();
const { updateOrganization } = store;
const { organization } = storeToRefs(store);
const queryClient = useQueryClient();

const form = ref<{
    prevent_overlapping_time_entries: boolean;
    employees_can_manage_tasks: boolean;
    breaks_enabled: boolean;
}>({
    prevent_overlapping_time_entries: false,
    employees_can_manage_tasks: false,
    breaks_enabled: false,
});

onMounted(async () => {
    form.value.prevent_overlapping_time_entries =
        organization.value?.prevent_overlapping_time_entries ?? false;
    form.value.employees_can_manage_tasks = organization.value?.employees_can_manage_tasks ?? false;
    form.value.breaks_enabled = organization.value?.breaks_enabled ?? false;
});

const mutation = useMutation({
    mutationFn: (values: Partial<UpdateOrganizationBody>) => updateOrganization(values),
    onSuccess: () => {
        queryClient.invalidateQueries({ queryKey: ['organization'] });
    },
});

async function submit() {
    await mutation.mutateAsync({
        prevent_overlapping_time_entries: form.value.prevent_overlapping_time_entries,
        employees_can_manage_tasks: form.value.employees_can_manage_tasks,
        breaks_enabled: form.value.breaks_enabled,
    });
}
</script>

<template>
    <FormSection>
        <!-- A8: plain section name and one helper line per toggle. -->
        <template #title>Time tracking</template>
        <template #description>
            Rules for how members track time and manage tasks in this organization.
        </template>

        <template #form>
            <div class="col-span-6 sm:col-span-4 space-y-4">
                <Field orientation="horizontal">
                    <Checkbox
                        id="preventOverlappingTimeEntries"
                        v-model:checked="form.prevent_overlapping_time_entries" />
                    <FieldContent>
                        <FieldLabel for="preventOverlappingTimeEntries"
                            >Prevent overlapping time entries</FieldLabel
                        >
                        <FieldDescription>
                            Blocks saving an entry that overlaps another of the same person's
                            entries. Overlaps that already exist are left as they are.
                        </FieldDescription>
                    </FieldContent>
                </Field>
                <Field orientation="horizontal">
                    <Checkbox
                        id="employeesCanManageTasks"
                        v-model:checked="form.employees_can_manage_tasks" />
                    <FieldContent>
                        <FieldLabel for="employeesCanManageTasks"
                            >Allow Employees to manage tasks</FieldLabel
                        >
                        <FieldDescription>
                            Employees can create, edit and delete tasks on the projects they can
                            see. Managers and admins always can.
                        </FieldDescription>
                    </FieldContent>
                </Field>
                <Field orientation="horizontal">
                    <Checkbox id="breaksEnabled" v-model:checked="form.breaks_enabled" />
                    <FieldContent>
                        <FieldLabel for="breaksEnabled">Allow tracking breaks</FieldLabel>
                        <FieldDescription>
                            Members can log breaks as their own entries, separate from work time.
                        </FieldDescription>
                    </FieldContent>
                </Field>
            </div>
        </template>

        <template #actions>
            <PrimaryButton :disabled="mutation.isPending.value" @click="submit">Save</PrimaryButton>
        </template>
    </FormSection>
</template>
