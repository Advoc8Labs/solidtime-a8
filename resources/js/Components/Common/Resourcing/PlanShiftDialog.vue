<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { weekDeltaLabel, type PlanShiftChoice, type PlanWindowChange } from './planVersions';

const props = defineProps<{
    /** The dates change being saved; null while closed. */
    change: PlanWindowChange | null;
    /** Lines "Fit to new dates" would stretch (the ones with hours). */
    fitCount: number;
    busy?: boolean;
}>();

const show = defineModel<boolean>('show', { default: false });

const emit = defineEmits<{
    confirm: [choice: PlanShiftChoice];
}>();

const dayjs = getDayJsInstance();
const choice = ref<PlanShiftChoice>('keep');

watch(show, (open) => {
    if (open && props.change) choice.value = props.change.defaultChoice;
});

function formatWindow(window: { starts_on: string | null; ends_on: string | null }): string {
    const from = window.starts_on ? dayjs(window.starts_on).format('MMM D, YYYY') : 'no start';
    const to = window.ends_on ? dayjs(window.ends_on).format('MMM D, YYYY') : 'no end';
    return `${from} – ${to}`;
}

const title = computed(() => {
    const change = props.change;
    if (!change) return '';
    if (change.startChanged && change.weeks !== null && change.weeks !== 0) {
        return `Project moved ${weekDeltaLabel(change.weeks)}`;
    }
    return 'Project dates changed';
});

const options = computed(() => {
    const change = props.change;
    const weeks = change?.weeks ?? 0;
    return [
        {
            value: 'shift' as const,
            label: change?.canShift ? `Shift everyone ${weekDeltaLabel(weeks)}` : 'Shift everyone',
            hint: change?.canShift
                ? 'Every line moves with the start. Same shape, same totals.'
                : 'Only when the start moves to another week.',
            disabled: !change?.canShift,
        },
        {
            value: 'keep' as const,
            label: 'Keep hours where they are',
            hint: 'Only the project dates change.',
            disabled: false,
        },
        {
            value: 'fit' as const,
            label: 'Fit to new dates',
            hint: change?.canFit
                ? `Each line's total is spread evenly over the new dates (${props.fitCount} line${props.fitCount === 1 ? '' : 's'}).`
                : 'Needs a start and an end date.',
            disabled: !change?.canFit || props.fitCount === 0,
        },
    ];
});

const submitLabel = computed(() => {
    switch (choice.value) {
        case 'shift':
            return 'Shift plan';
        case 'fit':
            return 'Fit plan';
        default:
            return 'Save dates';
    }
});

function submit() {
    if (props.busy) return;
    const selected = options.value.find((option) => option.value === choice.value);
    if (!selected || selected.disabled) return;
    emit('confirm', choice.value);
}
</script>

<template>
    <DialogModal closeable :show="show" max-width="lg" @close="show = false" @submit="submit">
        <template #title>{{ title }}</template>
        <template #content>
            <div v-if="change" class="space-y-3" data-testid="plan_shift_dialog">
                <p>
                    Project dates: {{ formatWindow(change.from) }} →
                    <b class="text-text-primary">{{ formatWindow(change.to) }}</b
                    >.
                    <template v-if="change.weeks !== null">
                        The start moves
                        <b class="text-text-primary" data-testid="plan_shift_weeks">{{
                            weekDeltaLabel(change.weeks)
                        }}</b
                        >.
                    </template>
                    What should happen to the plan?
                </p>
                <div class="space-y-2" role="radiogroup" aria-label="What to do with the plan">
                    <label
                        v-for="option in options"
                        :key="option.value"
                        class="flex items-start gap-2.5 rounded-lg border px-3 py-2.5 text-sm"
                        :class="[
                            choice === option.value
                                ? 'border-ring bg-card-background'
                                : 'border-card-border',
                            option.disabled ? 'opacity-50' : 'cursor-pointer',
                        ]">
                        <input
                            v-model="choice"
                            type="radio"
                            name="planShiftChoice"
                            :value="option.value"
                            :disabled="option.disabled"
                            class="mt-0.5 border-input-border"
                            :data-testid="`plan_shift_${option.value}`" />
                        <span>
                            <span class="font-medium text-text-primary">{{ option.label }}</span>
                            <span class="block text-xs text-text-tertiary">{{ option.hint }}</span>
                        </span>
                    </label>
                </div>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :loading="busy"
                data-testid="plan_shift_confirm"
                @click="submit">
                {{ submitLabel }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
