<script setup lang="ts">
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';

const show = defineModel('show', { default: false });
const saving = defineModel('saving', { default: false });

defineProps<{
    memberName: string;
}>();

const emit = defineEmits<{
    submit: [];
}>();
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false">
        <template #title> Transfer ownership </template>
        <template #content>
            <!-- A8: say what the current owner loses (MemberService::changeOwnership makes them an Admin) -->
            <p class="text-sm text-text-primary" data-testid="ownership_transfer_text">
                {{ memberName }} becomes the owner. You become an Admin and lose owner-only rights
                (delete organization, billing, transfer ownership). Only {{ memberName }} can
                transfer it back.
            </p>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false"> Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                @click="emit('submit')">
                Transfer ownership
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
