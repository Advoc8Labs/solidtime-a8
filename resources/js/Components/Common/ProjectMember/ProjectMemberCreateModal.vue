<script setup lang="ts">
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import { ref } from 'vue';
import type { CreateProjectMemberBody, ProjectMember } from '@/packages/api/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { useFocus } from '@vueuse/core';
import { useProjectMembersStore } from '@/utils/useProjectMembers';
import MemberCombobox from '@/Components/Common/Member/MemberCombobox.vue';
import BillableRateInput from '@/packages/ui/src/Input/BillableRateInput.vue';
import { getOrganizationCurrencyString } from '@/utils/money';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import BillableRateRepriceOption from '@/packages/ui/src/BillableRateRepriceOption.vue';
const { createProjectMember } = useProjectMembersStore();
const show = defineModel('show', { default: false });
const saving = ref(false);

const props = defineProps<{
    projectId: string;
    existingMembers: ProjectMember[];
}>();

const projectMember = ref<CreateProjectMemberBody>({
    member_id: '',
    billable_rate: null,
});

// A8: a project rate applies to new time; the member's existing entries on the project are re-priced only on request
const repriceExistingTimeEntries = ref(false);

async function submit() {
    await createProjectMember(props.projectId, {
        ...projectMember.value,
        update_existing_time_entries:
            projectMember.value.billable_rate !== null && repriceExistingTimeEntries.value,
    });
    show.value = false;
    repriceExistingTimeEntries.value = false;
    projectMember.value = {
        member_id: '',
        billable_rate: null,
    };
}

const projectNameInput = ref<HTMLInputElement | null>(null);

useFocus(projectNameInput, { initialValue: true });
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>
            <div class="flex space-x-2">
                <span>Add Project Member</span>
            </div>
        </template>

        <template #content>
            <div class="space-y-4">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <Field class="sm:col-span-2">
                        <FieldLabel for="project_member_member">Member</FieldLabel>
                        <MemberCombobox
                            id="project_member_member"
                            v-model="projectMember.member_id"
                            :hidden-members="props.existingMembers"></MemberCombobox>
                    </Field>
                    <Field>
                        <FieldLabel for="billable_rate">Project rate (optional)</FieldLabel>
                        <BillableRateInput
                            v-model="projectMember.billable_rate"
                            name="billable_rate"
                            :currency="getOrganizationCurrencyString()"></BillableRateInput>
                    </Field>
                </div>
                <FieldDescription>
                    Overrides this person's rate on this project only. Leave empty to use their
                    member or project rate.
                </FieldDescription>
                <BillableRateRepriceOption
                    v-if="projectMember.billable_rate"
                    id="project_member_reprice_existing_time_entries"
                    v-model="repriceExistingTimeEntries" />
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                @click="submit">
                Add Project Member
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
