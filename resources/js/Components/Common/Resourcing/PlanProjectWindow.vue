<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { CalendarDaysIcon } from '@heroicons/vue/16/solid';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { PlanProject, PlanVersionSummary, UpdateProjectPlanBody } from '@/packages/api/src';
import { weeksBetween } from './planGrid';
import { planStatusLabel } from './planVersions';

const props = defineProps<{
    project: PlanProject;
    readonly: boolean;
    /** Shown in the status chip as "Approved · v2". */
    latestVersion?: PlanVersionSummary | null;
}>();

const emit = defineEmits<{
    save: [body: UpdateProjectPlanBody];
}>();

const dayjs = getDayJsInstance();

const open = ref(false);
const startsOn = ref<string | null>(null);
const endsOn = ref<string | null>(null);
const isEstimate = ref(false);

watch(open, (isOpen) => {
    if (!isOpen) return;
    startsOn.value = props.project.starts_on;
    endsOn.value = props.project.ends_on;
    isEstimate.value = props.project.plan_status === 'estimate';
});

const statusLabel = computed(() => planStatusLabel(props.project.plan_status, props.latestVersion));

const windowLabel = computed(() => {
    const { starts_on: from, ends_on: to } = props.project;
    if (!from && !to) return 'No dates';
    if (from && to) {
        const weeks = weeksBetween(from, to).length;
        return `${dayjs(from).format('MMM D')} – ${dayjs(to).format('MMM D, YYYY')} · ${weeks} week${weeks === 1 ? '' : 's'}`;
    }
    return from
        ? `From ${dayjs(from).format('MMM D, YYYY')}`
        : `Until ${dayjs(to!).format('MMM D, YYYY')}`;
});

const invalid = computed(() => !!startsOn.value && !!endsOn.value && endsOn.value < startsOn.value);

function save() {
    if (invalid.value) return;
    const body: UpdateProjectPlanBody = {
        starts_on: startsOn.value,
        ends_on: endsOn.value,
    };
    if (props.project.plan_status !== 'approved') {
        body.plan_status = isEstimate.value ? 'estimate' : 'none';
    }
    emit('save', body);
    open.value = false;
}
</script>

<template>
    <div class="flex items-center gap-2 text-sm" data-testid="plan_project_window">
        <span
            class="rounded-full px-2 py-0.5 text-xs font-medium"
            :class="
                project.plan_status === 'approved'
                    ? 'bg-green-500/15 text-green-500'
                    : project.plan_status === 'estimate'
                      ? 'bg-amber-500/15 text-amber-500'
                      : 'bg-secondary text-text-secondary'
            "
            data-testid="plan_status_chip"
            >{{ statusLabel }}</span
        >
        <Popover v-if="!readonly" v-model:open="open">
            <PopoverTrigger as-child>
                <button
                    type="button"
                    class="flex items-center gap-1.5 rounded-md border border-input-border px-2 py-1 text-xs text-text-secondary hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <CalendarDaysIcon class="w-3.5" />
                    {{ windowLabel }}
                </button>
            </PopoverTrigger>
            <PopoverContent class="w-80 p-4 space-y-3" align="start">
                <div class="grid grid-cols-2 gap-3">
                    <Field>
                        <FieldLabel for="planWindowFrom">Starts</FieldLabel>
                        <ResourcingDateInput id="planWindowFrom" v-model="startsOn" clearable />
                    </Field>
                    <Field>
                        <FieldLabel for="planWindowTo">Ends</FieldLabel>
                        <ResourcingDateInput id="planWindowTo" v-model="endsOn" clearable />
                    </Field>
                </div>
                <p v-if="invalid" class="text-xs text-red-500">The end is before the start.</p>
                <label
                    v-if="project.plan_status !== 'approved'"
                    class="flex items-start gap-2 text-sm text-text-primary">
                    <input
                        v-model="isEstimate"
                        type="checkbox"
                        class="mt-0.5 rounded border-input-border" />
                    <span>
                        Estimate
                        <span class="block text-xs text-text-tertiary"
                            >All hours count as tentative until the plan is approved.</span
                        >
                    </span>
                </label>
                <div class="flex justify-end">
                    <PrimaryButton type="button" :disabled="invalid" @click="save"
                        >Save</PrimaryButton
                    >
                </div>
            </PopoverContent>
        </Popover>
        <span v-else class="text-xs text-text-secondary">{{ windowLabel }}</span>
    </div>
</template>
