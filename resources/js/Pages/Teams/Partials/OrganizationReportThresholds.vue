<script setup lang="ts">
// A8: thresholds of the plan vs actual flags and the utilization colours (organization settings).
import { computed, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useMutation, useQueryClient } from '@tanstack/vue-query';
import FormSection from '@/Components/FormSection.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import type { UpdateOrganizationBody } from '@/packages/api/src';
import { useOrganizationStore } from '@/utils/useOrganization';
import { parseThreshold } from '@/Components/Common/Utilization/utilizationSettings';

const store = useOrganizationStore();
const { organization } = storeToRefs(store);
const queryClient = useQueryClient();

const varianceThreshold = ref('');
const amberPoints = ref('');
watch(
    organization,
    (value) => {
        varianceThreshold.value = String(value?.plan_variance_threshold ?? 10);
        amberPoints.value = String(value?.utilization_amber_points ?? 10);
    },
    { immediate: true }
);

const parsedVariance = computed(() => parseThreshold(varianceThreshold.value, 1, 100));
const parsedAmber = computed(() => parseThreshold(amberPoints.value, 0, 100));
const isValid = computed(() => parsedVariance.value !== null && parsedAmber.value !== null);

const mutation = useMutation({
    mutationFn: (values: Partial<UpdateOrganizationBody>) => store.updateOrganization(values),
    onSuccess: () => {
        queryClient.invalidateQueries({ queryKey: ['organization'] });
        queryClient.invalidateQueries({ queryKey: ['utilization'] });
        queryClient.invalidateQueries({ queryKey: ['plan-vs-actual'] });
    },
});

async function submit() {
    if (parsedVariance.value === null || parsedAmber.value === null) return;
    await mutation.mutateAsync({
        plan_variance_threshold: parsedVariance.value,
        utilization_amber_points: parsedAmber.value,
    });
}
</script>

<template>
    <FormSection data-testid="organization_report_thresholds">
        <template #title>Report thresholds</template>
        <template #description>
            When a project counts as off plan in Plan vs actual, and when utilization turns amber or
            red.
        </template>

        <template #form>
            <div class="col-span-6 sm:col-span-4 space-y-4">
                <Field>
                    <FieldLabel for="planVarianceThreshold">Plan variance tolerance (%)</FieldLabel>
                    <TextInput
                        id="planVarianceThreshold"
                        v-model="varianceThreshold"
                        inputmode="numeric"
                        class="w-24" />
                    <FieldDescription>
                        Projects more than this many percent over or under their plan are flagged
                        (1–100).
                    </FieldDescription>
                </Field>
                <Field>
                    <FieldLabel for="utilizationAmberPoints"
                        >Utilization amber band (points)</FieldLabel
                    >
                    <TextInput
                        id="utilizationAmberPoints"
                        v-model="amberPoints"
                        inputmode="numeric"
                        class="w-24" />
                    <FieldDescription>
                        Green at or above the target, amber up to this many points under it, red
                        further under (0–100).
                    </FieldDescription>
                </Field>
            </div>
        </template>

        <template #actions>
            <PrimaryButton :disabled="!isValid || mutation.isPending.value" @click="submit"
                >Save</PrimaryButton
            >
        </template>
    </FormSection>
</template>
