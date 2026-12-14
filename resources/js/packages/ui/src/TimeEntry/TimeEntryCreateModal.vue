<script setup lang="ts">
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import { computed, nextTick, ref, watch } from 'vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import { TagIcon } from '@heroicons/vue/20/solid';
import { getDayJsInstance, getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import type {
    CreateClientBody,
    CreateProjectBody,
    Project,
    Client,
    CreateTimeEntryBody,
} from '@/packages/api/src';
import TagDropdown from '@/packages/ui/src/Tag/TagDropdown.vue';
import BillableIcon from '@/packages/ui/src/Icons/BillableIcon.vue';
import { useBillableRatesLock } from '@/packages/ui/src/utils/useBillableRatesLock';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '..';
import { billableNotCountedReason } from '@/packages/ui/src/utils/billableNotCountedReason';
import { Button } from '@/packages/ui/src/Buttons';
import TimeRangeFields from '@/packages/ui/src/TimeEntry/TimeRangeFields.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import { Field, FieldLabel } from '../field';
import type { Tag, Task } from '@/packages/api/src';

const show = defineModel<boolean>('show', { default: false });
const { locked: billableRatesLocked } = useBillableRatesLock();
const saving = ref(false);
const saveError = ref('');

const props = defineProps<{
    enableEstimatedTime: boolean;
    createTimeEntry: (entry: Omit<CreateTimeEntryBody, 'member_id'>) => Promise<void>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createTag: (name: string) => Promise<Tag | undefined>;
    tags: Tag[];
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    initialDescription?: string;
    start?: string;
    end?: string;
    currency: string;
    organizationBillableRate: number | null;
    canCreateProject: boolean;
    // Preselected project and task when the modal opens (the client follows the project)
    initialProjectId?: string | null;
    initialTaskId?: string | null;
    // Why the project was preselected, shown above the form
    suggestionNote?: string;
}>();

const description = ref<HTMLInputElement | null>(null);

watch(show, (value) => {
    if (value) {
        nextTick(() => {
            description.value?.focus();
        });
    }
});

const timeEntryDefaultValues = {
    description: '',
    notes: '',
    project_id: null as string | null,
    task_id: null as string | null,
    tags: [],
    billable: false,
    type: 'work' as CreateTimeEntryBody['type'],
    start: getDayJsInstance().utc().subtract(1, 'h').second(0).format(),
    end: getDayJsInstance().utc().second(0).format(),
};

const timeEntry = ref({
    ...timeEntryDefaultValues,
});

// update the localStart and localEnd when props.start or props.end get updates
watch(
    () => props.start,
    (value) => {
        if (value) {
            localStart.value = getLocalizedDayJs(value).format();
        }
    }
);
watch(
    () => props.end,
    (value) => {
        if (value) {
            localEnd.value = getLocalizedDayJs(value).format();
        }
    }
);

watch(
    () => timeEntry.value.project_id,
    (value) => {
        if (value) {
            // check if project is billable by default and set billable accordingly
            const project = props.projects.find((p) => p.id === value);
            if (project) {
                timeEntry.value.billable = project.is_billable;
            }
        }
    }
);

const localStart = ref(getLocalizedDayJs(timeEntryDefaultValues.start).format());

const localEnd = ref(getLocalizedDayJs(timeEntryDefaultValues.end).format());

watch(localStart, (value) => {
    timeEntry.value.start = getLocalizedDayJs(value).utc().format();
});

watch(localEnd, (value) => {
    timeEntry.value.end = getLocalizedDayJs(value).utc().format();
});

watch(show, (value) => {
    if (value) {
        saveError.value = '';
        const initialProject = props.initialProjectId
            ? props.projects.find((project) => project.id === props.initialProjectId)
            : undefined;
        const initialTask =
            initialProject && props.initialTaskId
                ? props.tasks.find(
                      (task) =>
                          task.id === props.initialTaskId && task.project_id === initialProject.id
                  )
                : undefined;
        timeEntry.value = {
            ...timeEntryDefaultValues,
            description: props.initialDescription ?? '',
            project_id: initialProject?.id ?? null,
            task_id: initialTask?.id ?? null,
            billable: initialProject?.is_billable ?? false,
        };
        localStart.value = getLocalizedDayJs(props.start ?? timeEntryDefaultValues.start).format();
        localEnd.value = getLocalizedDayJs(props.end ?? timeEntryDefaultValues.end).format();
        // Assign explicitly too, when opening again with unchanged times.
        timeEntry.value.start = getLocalizedDayJs(localStart.value).utc().format();
        timeEntry.value.end = getLocalizedDayJs(localEnd.value).utc().format();
    }
});

async function submit() {
    if (saving.value) return;
    saving.value = true;
    saveError.value = '';
    try {
        await props.createTimeEntry({ ...timeEntry.value });
        timeEntry.value = { ...timeEntryDefaultValues };
        localStart.value = getLocalizedDayJs(timeEntryDefaultValues.start).format();
        localEnd.value = getLocalizedDayJs(timeEntryDefaultValues.end).format();
        show.value = false;
    } catch (cause) {
        const error = cause as {
            response?: { data?: { message?: string; errors?: Record<string, string[]> } };
        };
        saveError.value =
            Object.values(error.response?.data?.errors ?? {})
                .flat()
                .join(' ') ||
            error.response?.data?.message ||
            'Could not save the time entry. Please try again.';
    } finally {
        saving.value = false;
    }
}

// A8: no project or an internal project/task: billable time won't count on Utilization (U-D2)
const billableNotCounted = computed(() =>
    billableNotCountedReason(timeEntry.value, props.projects, props.tasks)
);

const billableProxy = computed({
    get: () => (timeEntry.value.billable ? 'true' : 'false'),
    set: (value: string) => {
        timeEntry.value.billable = value === 'true';
    },
});
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>
            <div class="flex space-x-2">
                <span> Create manual time entry </span>
            </div>
        </template>

        <template #content>
            <p v-if="saveError" role="alert" class="text-sm text-red-500 pb-3">{{ saveError }}</p>
            <p
                v-if="suggestionNote && timeEntry.project_id"
                data-testid="time_entry_suggestion_note"
                class="text-xs text-text-secondary pb-3">
                {{ suggestionNote }}
            </p>
            <div class="sm:flex items-end space-y-2 sm:space-y-0 sm:space-x-4">
                <div class="flex-1">
                    <TextInput
                        id="description"
                        ref="description"
                        v-model="timeEntry.description"
                        aria-label="Description"
                        placeholder="What did you work on?"
                        type="text"
                        class="mt-1 block w-full"
                        @keydown.enter="submit" />
                </div>
            </div>
            <div class="flex flex-col sm:flex-row sm:items-end gap-2 pt-4">
                <div class="flex-1 min-w-0">
                    <TimeTrackerProjectTaskDropdown
                        v-model:project="timeEntry.project_id"
                        v-model:task="timeEntry.task_id"
                        variant="input"
                        size="default"
                        :clients
                        :create-project
                        :create-client
                        :can-create-project
                        :currency
                        :organization-billable-rate="organizationBillableRate"
                        :projects="projects"
                        :tasks="tasks"
                        :enable-estimated-time="enableEstimatedTime" />
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <TagDropdown
                        v-model="timeEntry.tags"
                        :create-tag
                        :tags="tags"
                        :show-no-tag-option="false">
                        <template #trigger>
                            <Button variant="input">
                                <TagIcon class="h-4 text-icon-default" />
                                <span>{{
                                    timeEntry.tags.length === 0
                                        ? 'Tags'
                                        : `${timeEntry.tags.length} Tag${timeEntry.tags.length > 1 ? 's' : ''}`
                                }}</span>
                            </Button>
                        </template>
                    </TagDropdown>
                    <Select v-model="billableProxy">
                        <SelectTrigger :show-chevron="false">
                            <SelectValue class="flex items-center gap-2">
                                <BillableIcon class="h-4 text-icon-default" />
                                <span>{{ timeEntry.billable ? 'Billable' : 'Non-Billable' }}</span>
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="true" :disabled="billableRatesLocked"
                                >Billable</SelectItem
                            >
                            <SelectItem value="false">Non Billable</SelectItem>
                            <p
                                v-if="billableNotCounted"
                                class="px-2 py-1.5 text-xs text-text-secondary max-w-64">
                                {{ billableNotCounted }}
                            </p>
                        </SelectContent>
                    </Select>
                </div>
            </div>
            <TimeRangeFields
                v-model:start="localStart"
                v-model:end="localEnd"
                show-hint
                class="pt-4"></TimeRangeFields>
            <Field class="pt-4">
                <FieldLabel for="timeEntryNotes">Notes</FieldLabel>
                <TextareaInput
                    id="timeEntryNotes"
                    v-model="timeEntry.notes"
                    :rows="3"
                    placeholder="Add notes, links or details" />
            </Field>
        </template>
        <template #footer>
            <SecondaryButton tabindex="2" @click="show = false"> Cancel</SecondaryButton>
            <PrimaryButton
                tabindex="2"
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                @click="submit">
                Create Time Entry
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
