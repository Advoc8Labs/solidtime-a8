<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useBookOntoProjectMutation } from '@/utils/useResourcingTeam';
import { bookingPlan, hoursToSeconds, weekLabel } from '@/Components/Common/Resourcing/teamView';

const props = defineProps<{
    memberId: string;
    memberName: string;
    monday: string;
    freeHours: number;
}>();

const show = defineModel<boolean>('show', { default: false });

const { projects } = useProjectsQuery();
const activeProjects = computed(() =>
    projects.value
        .filter((project) => !project.is_archived)
        .sort((a, b) => a.name.localeCompare(b.name))
);

const projectId = ref<string | null>(null);
const hours = ref<string | number>('');
const weeks = ref<string | number>(1);

watch(
    () => [show.value, props.memberId, props.monday] as const,
    ([open]) => {
        if (open) {
            projectId.value = null;
            hours.value = props.freeHours > 0 ? props.freeHours : '';
            weeks.value = 1;
        }
    },
    { immediate: true }
);

const hoursPerWeek = computed(() => {
    const seconds = hoursToSeconds(hours.value);
    return seconds !== null ? seconds / 3600 : null;
});
const weekTotal = computed(() => {
    const value = Number(weeks.value);
    return Number.isInteger(value) && value >= 1 && value <= 52 ? value : null;
});
const plan = computed(() =>
    hoursPerWeek.value !== null && weekTotal.value !== null
        ? bookingPlan(props.monday, hoursPerWeek.value, weekTotal.value)
        : null
);
const canSubmit = computed(
    () =>
        projectId.value !== null &&
        hoursPerWeek.value !== null &&
        hoursPerWeek.value > 0 &&
        hoursPerWeek.value <= 168 &&
        weekTotal.value !== null
);

const booking = useBookOntoProjectMutation();

async function submit() {
    if (!canSubmit.value || projectId.value === null || plan.value === null) {
        return;
    }
    await booking.mutateAsync({
        projectId: projectId.value,
        memberId: props.memberId,
        monday: props.monday,
        hoursPerWeek: hoursPerWeek.value ?? 0,
        weeks: weekTotal.value ?? 1,
    });
    show.value = false;
}
</script>

<template>
    <DialogModal closeable max-width="lg" :show="show" @close="show = false" @submit="submit">
        <template #title>Book {{ props.memberName }} onto a project</template>
        <template #content>
            <div class="space-y-4">
                <Field>
                    <FieldLabel for="teamBookProject">Project</FieldLabel>
                    <Select
                        :model-value="projectId ?? undefined"
                        @update:model-value="(value) => (projectId = (value as string) ?? null)">
                        <SelectTrigger id="teamBookProject" class="w-full">
                            <SelectValue placeholder="Pick a project" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="project in activeProjects"
                                :key="project.id"
                                :value="project.id">
                                <span class="flex items-center gap-2">
                                    <span
                                        class="inline-block size-2.5 rounded-full shrink-0"
                                        :style="{ backgroundColor: project.color }"></span>
                                    {{ project.name }}
                                </span>
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                <div class="grid grid-cols-2 gap-3">
                    <Field>
                        <FieldLabel for="teamBookHours">Hours per week</FieldLabel>
                        <TextInput
                            id="teamBookHours"
                            v-model="hours"
                            name="teamBookHours"
                            type="number"
                            min="0"
                            max="168"
                            step="0.25" />
                    </Field>
                    <Field>
                        <FieldLabel for="teamBookWeeks">Weeks</FieldLabel>
                        <TextInput
                            id="teamBookWeeks"
                            v-model="weeks"
                            name="teamBookWeeks"
                            type="number"
                            min="1"
                            max="52"
                            step="1" />
                    </Field>
                </div>
                <FieldDescription v-if="plan">
                    From the week of {{ weekLabel(plan.starts_on) }} to the week of
                    {{ weekLabel(plan.weeks[plan.weeks.length - 1] ?? plan.starts_on) }}. If
                    {{ props.memberName }} is already on the plan, the hours are added to their
                    line.
                </FieldDescription>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :disabled="!canSubmit || booking.isPending.value"
                @click="submit">
                Book
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
