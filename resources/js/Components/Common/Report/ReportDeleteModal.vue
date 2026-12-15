<script setup lang="ts">
/**
 * A8: confirm before deleting a saved report, and say that a public link stops working.
 */
import { computed } from 'vue';
import type { Report } from '@/packages/api/src';
import Modal from '@/packages/ui/src/Modal.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { reportDeleteMessage } from '@/Components/Common/Report/reportDelete';

const props = defineProps<{
    report: Report;
    deleting?: boolean;
}>();

const show = defineModel<boolean>('show', { default: false });

const emit = defineEmits<{
    confirm: [];
}>();

const message = computed(() => reportDeleteMessage(props.report));
</script>

<template>
    <Modal :show="show" max-width="md" @close="show = false">
        <div class="p-6" data-testid="report_delete_modal">
            <h2 class="text-lg font-medium text-text-primary">Delete report</h2>
            <p class="mt-4 text-sm text-text-secondary">{{ message }}</p>
            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton @click="show = false">Cancel</SecondaryButton>
                <DangerButton :disabled="deleting" @click="emit('confirm')">Delete</DangerButton>
            </div>
        </div>
    </Modal>
</template>
