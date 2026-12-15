<script setup lang="ts">
/**
 * A8: confirms a billable rate change. New time always uses the new rate; existing billable time entries are
 * re-priced only if the user ticks the option (default off). Emits submit with that choice.
 */
import { ref, watch } from 'vue';
import PrimaryButton from './Buttons/PrimaryButton.vue';
import DialogModal from './DialogModal.vue';
import SecondaryButton from './Buttons/SecondaryButton.vue';
import BillableRateRepriceOption from './BillableRateRepriceOption.vue';

const show = defineModel('show', { default: false });
const saving = defineModel('saving', { default: false });

const emit = defineEmits<{
    submit: [updateExistingTimeEntries: boolean];
    cancel: [];
}>();

withDefaults(
    defineProps<{
        title?: string;
    }>(),
    { title: 'Change billable rate' }
);

const reprice = ref(false);
watch(show, (isShown) => {
    if (isShown) {
        reprice.value = false;
    }
});

function cancel() {
    show.value = false;
    emit('cancel');
}
</script>

<template>
    <DialogModal closeable :show="show" @close="cancel">
        <template #title>
            {{ title }}
        </template>
        <template #content>
            <div class="space-y-4">
                <div class="space-y-1 text-sm text-text-primary">
                    <slot></slot>
                    <p class="text-text-secondary">
                        New time uses the new rate. Existing time entries keep the rate they were
                        tracked with.
                    </p>
                </div>
                <BillableRateRepriceOption v-model="reprice" />
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="cancel"> Cancel </SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                data-testid="save_billable_rate"
                @click="emit('submit', reprice)">
                {{ reprice ? 'Save and re-price entries' : 'Save rate' }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
