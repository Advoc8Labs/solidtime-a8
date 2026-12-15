<script setup lang="ts">
import { Field, FieldDescription, FieldLabel } from '../field';
import BillableRateInput from '@/packages/ui/src/Input/BillableRateInput.vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '..';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import { computed, inject, onMounted, ref, watch, type ComputedRef } from 'vue';
import type { Organization } from '@/packages/api/src';
import { formatCents } from '../utils/money';
import { noProjectRateExplanation } from './projectRate';
import BillableIcon from '@/packages/ui/src/Icons/BillableIcon.vue';
import { useBillableRatesLock } from '../utils/useBillableRatesLock';

const props = defineProps<{
    currency: string;
    organizationBillableRate: number | null;
}>();

const { locked: billableRatesLocked } = useBillableRatesLock();

type RateType = 'default-rate' | 'custom-rate';

const billableDefault = ref<'billable' | 'non-billable'>('non-billable');
const rateType = ref<RateType>('default-rate');
const originallyBillable = ref(false);
const billableFlagLocked = computed(() => billableRatesLocked.value && !originallyBillable.value);

const billableRate = defineModel<number | null>('billableRate');
const isBillable = defineModel<boolean>('isBillable');

onMounted(() => {
    originallyBillable.value = isBillable.value === true;
    if (isBillable.value === true) {
        billableDefault.value = 'billable';
        rateType.value = billableRate.value ? 'custom-rate' : 'default-rate';
    }
});

watch(billableDefault, () => {
    if (billableDefault.value === 'non-billable') {
        isBillable.value = false;
    } else {
        isBillable.value = true;
    }
});

watch(rateType, () => {
    if (rateType.value === 'default-rate') {
        billableRate.value = null;
    } else if (rateType.value === 'custom-rate') {
        billableDefault.value = 'billable';
        isBillable.value = true;
        if (!billableRate.value) {
            billableRate.value = props.organizationBillableRate ?? null;
        }
    }
});

const displayedRate = computed({
    get() {
        if (rateType.value === 'default-rate') {
            return props.organizationBillableRate ?? null;
        }
        return billableRate.value;
    },
    set(value: number | null) {
        if (rateType.value === 'custom-rate') {
            billableRate.value = value;
        }
    },
});

const billableDescription = computed(() => {
    if (billableFlagLocked.value) {
        return 'Your organization’s plan does not allow enabling billable projects.';
    }
    if (billableDefault.value === 'non-billable') {
        return 'New time entries for this project will not be marked billable by default.';
    }
    return 'New time entries for this project will be marked billable by default.';
});

// A8: without a project rate each person's own rate applies (BillableRateService: project member, project,
// member, organization), not "the organization rate"
const organization = inject<ComputedRef<Organization> | undefined>('organization', undefined);
const noProjectRateText = computed(() =>
    noProjectRateExplanation(
        props.organizationBillableRate !== null
            ? formatCents(
                  props.organizationBillableRate,
                  props.currency,
                  organization?.value?.currency_format,
                  organization?.value?.currency_symbol,
                  organization?.value?.number_format
              )
            : null
    )
);

const emit = defineEmits(['submit']);
</script>

<template>
    <Field>
        <FieldLabel for="billable" :icon="BillableIcon">Billable Default</FieldLabel>
        <Select v-model="billableDefault">
            <SelectTrigger id="billable">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="non-billable">Non-billable</SelectItem>
                <SelectItem value="billable" :disabled="billableFlagLocked">Billable</SelectItem>
            </SelectContent>
        </Select>
        <FieldDescription>{{ billableDescription }}</FieldDescription>
    </Field>
    <Field>
        <FieldLabel :icon="BillableIcon" for="billableRateType">Billable Rate</FieldLabel>
        <BillableRateInput
            v-if="billableRatesLocked"
            v-model="displayedRate"
            :currency="currency"
            name="billableRate" />
        <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <Select v-model="rateType">
                <SelectTrigger id="billableRateType">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="default-rate">No project rate</SelectItem>
                    <SelectItem value="custom-rate">Custom Rate</SelectItem>
                </SelectContent>
            </Select>
            <div
                v-if="rateType === 'default-rate'"
                class="flex h-9 items-center gap-1.5 rounded-md border border-input-border px-3 text-sm text-text-secondary"
                data-testid="no_project_rate">
                Each person's own rate
                <InfoTip label="No project rate" :text="noProjectRateText" />
            </div>
            <BillableRateInput
                v-else
                v-model="displayedRate"
                :currency="currency"
                name="billableRate"
                @keydown.enter="emit('submit')" />
        </div>
    </Field>
</template>

<style scoped></style>
