<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useNotificationsStore } from '@/utils/notification';
import type { PlanImportMode, PlanProject } from '@/packages/api/src';
import { formatHours } from './planGrid';
import {
    copySourceProjects,
    defaultFirstWeek,
    parseScalePercent,
    scaledSeconds,
    sourcePlanSummary,
} from './planImport';
import { useProjectPlanQuery } from './useProjectPlan';
import { usePlanImport } from './usePlanImport';

const props = defineProps<{
    project: PlanProject;
    /** Whether the plan already has lines (then the add/replace choice is shown). */
    hasLines: boolean;
}>();

const show = defineModel<boolean>('show', { default: false });

const dayjs = getDayJsInstance();
const { addNotification } = useNotificationsStore();
const planImport = usePlanImport();

const search = ref('');
const sourceId = ref<string | null>(null);
const firstWeek = ref<string | null>(null);
const includeRoles = ref(true);
const scaleText = ref('');
const copyMode = ref<PlanImportMode>('add');
const busy = ref(false);

watch(show, (open) => {
    if (!open) return;
    search.value = '';
    sourceId.value = null;
    firstWeek.value = defaultFirstWeek(props.project.starts_on, dayjs().format('YYYY-MM-DD'));
    includeRoles.value = true;
    scaleText.value = '';
    copyMode.value = 'add';
    busy.value = false;
});

const { projects, isLoading: projectsLoading } = useProjectsQuery();
const candidates = computed(() =>
    copySourceProjects(projects.value, props.project.id, search.value)
);

// The source plan, for the summary (lines come with all their weeks whatever the range)
const { plan: sourcePlan, isFetching: sourceLoading } = useProjectPlanQuery(
    () => sourceId.value ?? '',
    null,
    () => show.value && sourceId.value !== null
);
const summary = computed(() =>
    sourcePlan.value && sourcePlan.value.project.id === sourceId.value
        ? sourcePlanSummary(sourcePlan.value.lines, includeRoles.value)
        : null
);

const scale = computed(() => parseScalePercent(scaleText.value));
const scaleInvalid = computed(() => scale.value === 'invalid');
const scaledTotal = computed(() =>
    summary.value && scale.value !== 'invalid'
        ? scaledSeconds(summary.value.totalSeconds, scale.value)
        : null
);

const canSubmit = computed(
    () =>
        !busy.value &&
        sourceId.value !== null &&
        firstWeek.value !== null &&
        !scaleInvalid.value &&
        (summary.value === null || summary.value.totalSeconds > 0)
);

async function submit() {
    if (!canSubmit.value || sourceId.value === null) return;
    busy.value = true;
    try {
        const lineCount = await planImport.copy(props.project.id, sourceId.value, {
            first_week: firstWeek.value,
            include_roles: includeRoles.value,
            scale_percent: scale.value === 'invalid' ? null : scale.value,
            mode: copyMode.value,
        });
        addNotification(
            'success',
            'Plan copied',
            `The plan has ${lineCount} line${lineCount === 1 ? '' : 's'} now.`
        );
        show.value = false;
    } catch {
        // The notification already says what went wrong
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>Copy the plan of a past project</template>
        <template #content>
            <div class="space-y-4" data-testid="plan_copy_modal">
                <TextInput
                    v-model="search"
                    class="w-full"
                    placeholder="Search projects"
                    aria-label="Search projects" />
                <div
                    class="max-h-56 overflow-y-auto rounded-lg border border-card-border divide-y divide-card-background-separator"
                    role="radiogroup"
                    aria-label="Projects">
                    <p v-if="projectsLoading" class="px-3 py-3 text-sm text-text-tertiary">
                        Loading projects…
                    </p>
                    <p
                        v-else-if="candidates.length === 0"
                        class="px-3 py-3 text-sm text-text-tertiary">
                        No project matches “{{ search }}”.
                    </p>
                    <label
                        v-for="candidate in candidates"
                        :key="candidate.id"
                        class="flex items-center gap-3 px-3 py-2 cursor-pointer"
                        :class="sourceId === candidate.id ? 'bg-accent-300/10' : ''">
                        <input
                            v-model="sourceId"
                            type="radio"
                            name="planCopySource"
                            :value="candidate.id"
                            :aria-label="candidate.name" />
                        <span
                            class="h-2.5 w-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: candidate.color }"></span>
                        <span class="flex-1 min-w-0 truncate text-sm text-text-primary">
                            {{ candidate.name }}
                        </span>
                        <span v-if="candidate.is_archived" class="text-xs text-text-tertiary"
                            >archived</span
                        >
                    </label>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <Field>
                        <FieldLabel for="planCopyFirstWeek">Starts in the week of</FieldLabel>
                        <ResourcingDateInput id="planCopyFirstWeek" v-model="firstWeek" />
                    </Field>
                    <Field>
                        <FieldLabel for="planCopyScale">Scale hours (%)</FieldLabel>
                        <TextInput
                            id="planCopyScale"
                            v-model="scaleText"
                            inputmode="numeric"
                            placeholder="100" />
                    </Field>
                </div>
                <label class="flex items-center gap-2 text-sm text-text-primary">
                    <input
                        v-model="includeRoles"
                        type="checkbox"
                        class="rounded border-input-border" />
                    Copy role-only lines too
                </label>
                <p v-if="scaleInvalid" class="text-sm text-red-500">
                    Type a whole percentage from 1 to 1000, or leave it empty.
                </p>

                <div
                    v-if="sourceId"
                    class="rounded-lg border border-card-border bg-secondary px-3 py-2 text-sm"
                    data-testid="plan_copy_summary">
                    <span v-if="sourceLoading && !summary" class="text-text-tertiary"
                        >Loading the plan…</span
                    >
                    <template v-else-if="summary">
                        <span v-if="summary.totalSeconds === 0" class="text-text-secondary">
                            This project has no planned hours to copy.
                        </span>
                        <span v-else class="text-text-secondary">
                            {{ summary.lineCount }} line{{ summary.lineCount === 1 ? '' : 's' }},
                            {{ formatHours(scaledTotal ?? summary.totalSeconds) }} h over
                            {{ summary.weekCount }} week{{ summary.weekCount === 1 ? '' : 's' }}.
                            The first week ({{ dayjs(summary.firstWeek!).format('D MMM YYYY') }})
                            moves to the week of
                            {{ firstWeek ? dayjs(firstWeek).format('D MMM YYYY') : '…' }}.
                        </span>
                    </template>
                </div>

                <Field v-if="hasLines">
                    <FieldLabel for="planCopyMode">People already on the plan</FieldLabel>
                    <select
                        id="planCopyMode"
                        v-model="copyMode"
                        class="h-9 rounded-md border-input-border bg-input-background text-sm text-text-primary">
                        <option value="add">Add the copied hours to their hours</option>
                        <option value="replace">Replace their hours with the copied ones</option>
                    </select>
                </Field>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :disabled="!canSubmit"
                data-testid="plan_copy_submit"
                @click="submit">
                {{ busy ? 'Copying…' : 'Copy plan' }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
