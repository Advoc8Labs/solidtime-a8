<script setup lang="ts">
import { computed } from 'vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import type { MemberEmploymentType } from '@/packages/api/src';
import {
    contractCapPeriodOptions,
    inheritedTargetPlaceholder,
    isCapHintedEmploymentType,
    MAX_UTILIZATION_TARGET,
    type MemberUtilizationFormData,
    resolveInheritedTarget,
    targetSourceLabel,
} from '@/Components/Common/Utilization/utilizationSettings';
import { useUtilizationTargetDefaultsQuery } from '@/utils/useUtilizationSettings';

const props = defineProps<{
    // The member's current (unsaved) attributes, the inherited target follows them while editing
    employmentType: MemberEmploymentType;
    jobTitle: string;
    department: string;
    // Load the organization defaults only while the modal is open
    active: boolean;
}>();

const form = defineModel<MemberUtilizationFormData>({ required: true });

const { targetDefaults } = useUtilizationTargetDefaultsQuery(() => props.active);

const inherited = computed(() =>
    resolveInheritedTarget(targetDefaults.value, {
        job_title: props.jobTitle,
        department: props.department,
        employment_type: props.employmentType,
    })
);

function toNumberOrNull(value: number | string | null): number | null {
    if (value === null || value === '') {
        return null;
    }
    const parsed = Number(String(value).replace(',', '.'));
    return Number.isFinite(parsed) ? parsed : null;
}

const target = computed({
    get: () => form.value.utilization_target,
    set: (value: number | string | null) => {
        form.value.utilization_target = toNumberOrNull(value);
    },
});

const capHours = computed({
    get: () => form.value.contract_cap_hours,
    set: (value: number | string | null) => {
        form.value.contract_cap_hours = toNumberOrNull(value);
    },
});

const hasCap = computed(() => form.value.contract_cap_hours !== null);
</script>

<template>
    <div class="space-y-4">
        <Field>
            <FieldLabel for="memberUtilizationTarget">Utilization target (%)</FieldLabel>
            <TextInput
                id="memberUtilizationTarget"
                v-model="target"
                name="memberUtilizationTarget"
                type="number"
                min="0"
                :max="MAX_UTILIZATION_TARGET"
                step="1"
                :placeholder="inheritedTargetPlaceholder(inherited)" />
            <FieldDescription>
                Billable client hours as a share of available capacity.
                <template v-if="inherited">
                    Leave empty to use {{ inherited.target }}% from
                    {{ targetSourceLabel(inherited) }}.
                </template>
                <template v-else>
                    Leave empty to use the organization default, none matches yet.
                </template>
            </FieldDescription>
        </Field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
            <Field>
                <FieldLabel for="memberContractCap">Contract cap (hours)</FieldLabel>
                <TextInput
                    id="memberContractCap"
                    v-model="capHours"
                    name="memberContractCap"
                    type="number"
                    min="0"
                    step="0.5"
                    placeholder="No cap" />
            </Field>
            <Field>
                <FieldLabel id="memberContractCapPeriodLabel">Cap period</FieldLabel>
                <div
                    role="radiogroup"
                    aria-labelledby="memberContractCapPeriodLabel"
                    class="grid grid-cols-2 rounded-md border border-input-border overflow-hidden"
                    :class="{ 'opacity-50': !hasCap }">
                    <button
                        v-for="option in contractCapPeriodOptions"
                        :key="option.value"
                        type="button"
                        role="radio"
                        :aria-checked="form.contract_cap_period === option.value"
                        :data-state="
                            form.contract_cap_period === option.value ? 'active' : 'inactive'
                        "
                        :disabled="!hasCap"
                        class="h-9 text-sm font-medium text-text-tertiary hover:text-text-primary border-r last:border-r-0 border-input-border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring disabled:cursor-not-allowed data-[state=active]:bg-tab-background data-[state=active]:text-text-primary"
                        @click="form.contract_cap_period = option.value">
                        {{ option.label }}
                    </button>
                </div>
            </Field>
        </div>
        <FieldDescription v-if="isCapHintedEmploymentType(employmentType)">
            For freelancers and crew: the cap is checked against all tracked hours (billable or not)
            and against planned hours for future months. "Whole contract" covers their availability
            window.
        </FieldDescription>
        <FieldDescription v-else>
            Optional for anyone. Leave the hours empty for no cap.
        </FieldDescription>
    </div>
</template>
