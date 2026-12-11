<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import type { ClientSignoff, PlanVersionDetail, ProjectPlan } from '@/packages/api/src';
import { useNotificationsStore } from '@/utils/notification';
import PlanDiffList from './PlanDiffList.vue';
import { SIGNOFF_OPTIONS, formatSignedMoney } from './planVersions';
import { usePlanVersionActions } from './usePlanVersions';

const REASON_MAX = 2000;

const props = defineProps<{
    plan: ProjectPlan;
    showMoney: boolean;
    formatMoney: (cents: number) => string;
}>();

const show = defineModel<boolean>('show', { default: false });

const { fetchLiveDiff, saveChange } = usePlanVersionActions(() => props.plan.project.id);
const { addNotification } = useNotificationsStore();

const detail = ref<PlanVersionDetail | null>(null);
const loading = ref(false);
const loadFailed = ref(false);
const reason = ref('');
const signoff = ref<ClientSignoff>('not_needed');
const saving = ref(false);

const latest = computed(() => props.plan.latest_version);
const nextNumber = computed(() => (latest.value?.number ?? 0) + 1);

async function load() {
    if (!latest.value) return;
    loading.value = true;
    loadFailed.value = false;
    detail.value = null;
    try {
        detail.value = await fetchLiveDiff(latest.value.id);
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

watch(show, (open) => {
    if (!open) return;
    reason.value = '';
    signoff.value = 'not_needed';
    saving.value = false;
    void load();
});

const diff = computed(() => detail.value?.diff ?? null);

const billableDelta = computed(() => {
    const live = props.plan.totals.planned_billable;
    const version = latest.value?.total_billable;
    return typeof live === 'number' && typeof version === 'number' ? live - version : null;
});

const reasonTrimmed = computed(() => reason.value.trim());
const reasonTooLong = computed(() => reasonTrimmed.value.length > REASON_MAX);
const canSubmit = computed(
    () =>
        !saving.value &&
        !loading.value &&
        !!diff.value &&
        diff.value.change_count > 0 &&
        reasonTrimmed.value !== '' &&
        !reasonTooLong.value
);

async function submit() {
    if (!canSubmit.value) return;
    saving.value = true;
    try {
        const version = await saveChange({
            reason: reasonTrimmed.value,
            client_signoff: signoff.value,
        });
        addNotification('success', `Saved as change ${version.number}`);
        show.value = false;
    } catch {
        // The notification store showed the error.
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>Save as change {{ nextNumber }}</template>
        <template #content>
            <div class="space-y-4" data-testid="plan_change_dialog">
                <div v-if="loading" class="flex justify-center py-6">
                    <LoadingSpinner />
                </div>
                <p v-else-if="loadFailed" class="text-sm text-red-400">
                    The changes could not be loaded.
                    <button type="button" class="underline" @click="load">Try again</button>
                </p>
                <template v-else-if="diff">
                    <p v-if="diff.change_count === 0" class="text-sm">
                        Nothing changed since v{{ latest?.number }}.
                    </p>
                    <PlanDiffList
                        v-else
                        :diff="diff"
                        :billable-delta="showMoney ? billableDelta : null"
                        :format-signed-money="(cents) => formatSignedMoney(cents, formatMoney)" />
                </template>

                <Field>
                    <FieldLabel for="planChangeReason">Reason (shown in history)</FieldLabel>
                    <TextareaInput
                        id="planChangeReason"
                        v-model="reason"
                        :rows="2"
                        required
                        placeholder="e.g. Extra producer day onsite"
                        data-testid="plan_change_reason" />
                    <p v-if="reasonTooLong" class="text-xs text-red-400">
                        At most {{ REASON_MAX }} characters.
                    </p>
                </Field>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-text-primary mb-1">
                        Client sign-off
                    </legend>
                    <label
                        v-for="option in SIGNOFF_OPTIONS"
                        :key="option.value"
                        class="flex items-start gap-2 text-sm text-text-primary">
                        <input
                            v-model="signoff"
                            type="radio"
                            name="planChangeSignoff"
                            :value="option.value"
                            class="mt-0.5 border-input-border"
                            :data-testid="`plan_change_signoff_${option.value}`" />
                        <span>
                            {{ option.label }}
                            <span class="block text-xs text-text-tertiary">{{ option.hint }}</span>
                        </span>
                    </label>
                </fieldset>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :disabled="!canSubmit"
                data-testid="plan_change_save"
                @click="submit">
                Save change
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
