<script setup lang="ts">
/**
 * A8: asks before a row is deleted (projects, clients and tags used to go on the first click).
 */
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';

const show = defineModel<boolean>('show', { default: false });

defineProps<{
    title: string;
    message: string;
}>();

const emit = defineEmits<{
    confirm: [];
}>();

function confirm() {
    show.value = false;
    emit('confirm');
}
</script>

<template>
    <ConfirmationModal :show="show" max-width="md" @close="show = false">
        <template #title>{{ title }}</template>
        <template #content>{{ message }}</template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <DangerButton class="ms-3" data-testid="confirm_delete" @click="confirm">
                Delete
            </DangerButton>
        </template>
    </ConfirmationModal>
</template>
