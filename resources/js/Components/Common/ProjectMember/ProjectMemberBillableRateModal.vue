<script setup lang="ts">
import { getOrganizationCurrencyString } from '@/utils/money';
import BillableRateModal from '@/packages/ui/src/BillableRateModal.vue';
import { formatCents } from '@/packages/ui/src/utils/money';
import { inject, type ComputedRef } from 'vue';
import type { Organization } from '@/packages/api/src';

const show = defineModel('show', { default: false });
const saving = defineModel('saving', { default: false });

const organization = inject<ComputedRef<Organization>>('organization');

defineProps<{
    newBillableRate?: number | null;
    memberName?: string;
}>();

defineEmits<{
    submit: [updateExistingTimeEntries: boolean];
    cancel: [];
}>();
</script>

<template>
    <BillableRateModal
        v-model:show="show"
        v-model:saving="saving"
        @submit="(reprice: boolean) => $emit('submit', reprice)"
        @cancel="$emit('cancel')">
        <p>
            The project rate of {{ memberName }} changes to
            <strong>{{
                newBillableRate
                    ? formatCents(
                          newBillableRate,
                          getOrganizationCurrencyString(),
                          organization?.currency_format,
                          organization?.currency_symbol,
                          organization?.number_format
                      )
                    : 'no project rate for this person (their member or the project rate applies)'
            }}</strong
            >.
        </p>
    </BillableRateModal>
</template>

<style scoped></style>
