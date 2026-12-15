<script setup lang="ts">
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import TimeTrackerStartStop from '@/packages/ui/src/TimeTrackerStartStop.vue';
import TimeEntryRangeSelector from '@/packages/ui/src/TimeEntry/TimeEntryRangeSelector.vue';
import type {
    Client,
    CreateClientBody,
    CreateProjectBody,
    Member,
    Project,
    Tag,
    Task,
    TimeEntry,
} from '@/packages/api/src';
import TimeEntryDescriptionInput from '@/packages/ui/src/TimeEntry/TimeEntryDescriptionInput.vue';
import TimeEntryRowTagDropdown from '@/packages/ui/src/TimeEntry/TimeEntryRowTagDropdown.vue';
import TimeEntryRowDurationInput from '@/packages/ui/src/TimeEntry/TimeEntryRowDurationInput.vue';
import TimeEntryMoreOptionsDropdown from '@/packages/ui/src/TimeEntry/TimeEntryMoreOptionsDropdown.vue';
import { TimeEntryEditModal } from '@/packages/ui/src';
import BillableToggleButton from '@/packages/ui/src/Input/BillableToggleButton.vue';
import { billableNotCountedReason } from '@/packages/ui/src/utils/billableNotCountedReason';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { useBreaksEnabled } from '@/packages/ui/src/utils/useBreaksEnabled';
import { computed, ref } from 'vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import {
    Checkbox,
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
} from '@/packages/ui/src';
import { PlayIcon, PencilIcon, DocumentDuplicateIcon, TrashIcon } from '@heroicons/vue/20/solid';
import BreakLabel from '@/packages/ui/src/TimeEntry/BreakLabel.vue';
import BreakPlacementHintButton from '@/packages/ui/src/TimeEntry/BreakPlacementHintButton.vue';
import type { BreakPlacementHint } from '@/packages/ui/src/utils/breakPlacement';
import type { CreateTimeEntryBody } from '@/packages/api/src';
import { LockClosedIcon } from '@heroicons/vue/16/solid';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import { lockedDayHint, type LockedDayStatus } from '@/packages/ui/src/TimeEntry/timeEntryActions';

const props = defineProps<{
    timeEntry: TimeEntry;
    indent?: boolean;
    projects: Project[];
    tasks: Task[];
    tags: Tag[];
    clients: Client[];
    members?: Member[];
    createTag: (name: string) => Promise<Tag | undefined>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    onStartStopClick: () => void;
    deleteTimeEntry: () => void;
    duplicateTimeEntry?: () => void;
    updateTimeEntry: (timeEntry: TimeEntry) => void;
    createTimeEntry?: (entry: Omit<CreateTimeEntryBody, 'member_id'>) => void;
    placementHint?: BreakPlacementHint | null;
    fixInCalendar?: (date: string) => void;
    currency: string;
    organizationBillableRate: number | null;
    showMember?: boolean;
    showDate?: boolean;
    selected?: boolean;
    canCreateProject: boolean;
    enableEstimatedTime: boolean;
    isReport?: boolean;
    /** A8: another timer runs, so starting this one stops it (said in the button's tooltip) */
    timerRunning?: boolean;
    /** A8: the entry's day is submitted or approved on the Timesheet, so the row is read-only */
    lockedStatus?: LockedDayStatus | null;
}>();

const emit = defineEmits<{ selected: []; unselected: [] }>();

const showEditModal = ref(false);

const breaksEnabled = useBreaksEnabled();

const isBreak = computed(() => props.timeEntry.type === 'break');
const billableNotCounted = computed(() =>
    billableNotCountedReason(props.timeEntry, props.projects, props.tasks)
);

// Continue/Duplicate create a new entry of the same type, which the server
// rejects for breaks when breaks are disabled for the organization
const canRecreate = computed(() => !isBreak.value || breaksEnabled.value);

const showPlacementHint = computed(
    () => isBreak.value && props.placementHint != null && props.placementHint.misplaced
);

const breakFixDate = computed(() => getLocalizedDayJs(props.timeEntry.start).format('YYYY-MM-DD'));

const isRunning = computed(() => !!(props.timeEntry.start && !props.timeEntry.end));
const startStopLabel = computed(() => {
    if (isRunning.value) {
        return 'Stop timer';
    }
    return props.timerRunning
        ? 'Stops your current timer and starts this one'
        : 'Start a new timer with these details';
});

const locked = computed(() => !!props.lockedStatus);
const lockedHint = computed(() => (props.lockedStatus ? lockedDayHint(props.lockedStatus) : ''));

function updateTimeEntryDescription(description: string) {
    props.updateTimeEntry({ ...props.timeEntry, description });
}

function updateTimeEntryTags(tags: string[]) {
    props.updateTimeEntry({ ...props.timeEntry, tags });
}

function updateTimeEntryBillable(billable: boolean) {
    props.updateTimeEntry({ ...props.timeEntry, billable });
}

function updateStartEndTime(start: string, end: string | null) {
    props.updateTimeEntry({ ...props.timeEntry, start, end });
}

function updateProjectAndTask(projectId: string, taskId: string) {
    const project = props.projects.find((p) => p.id === projectId);
    props.updateTimeEntry({
        ...props.timeEntry,
        project_id: projectId,
        task_id: taskId,
        billable: project ? project.is_billable : props.timeEntry.billable,
    });
}

const memberName = computed(() => {
    if (props.members) {
        const member = props.members.find((member) => member.user_id === props.timeEntry.user_id);
        if (member) {
            return member.name;
        }
    }
    return '';
});

function onSelectChange(checked: boolean) {
    if (checked) {
        emit('selected');
    } else {
        emit('unselected');
    }
}

function handleEdit() {
    showEditModal.value = true;
}

async function handleUpdateTimeEntry(updatedEntry: TimeEntry) {
    props.updateTimeEntry(updatedEntry);
    showEditModal.value = false;
}

async function handleDeleteTimeEntry() {
    props.deleteTimeEntry();
    showEditModal.value = false;
}
</script>

<template>
    <ContextMenu>
        <ContextMenuTrigger as-child>
            <div
                class="border-b border-default-background-separator transition min-w-0 bg-row-background"
                data-testid="time_entry_row">
                <MainContainer class="min-w-0">
                    <div class="@xl:flex py-2 min-w-0 items-center justify-between group">
                        <!-- Desktop layout -->
                        <!-- A8: a disabled fieldset makes a locked day's entry read-only -->
                        <fieldset
                            :disabled="locked"
                            class="hidden @lg:flex items-center min-w-0 m-0 p-0 border-0">
                            <Checkbox :checked="selected" @update:checked="onSelectChange" />
                            <div v-if="indent === true" class="w-10 h-7"></div>
                            <TimeEntryDescriptionInput
                                v-if="!isBreak"
                                class="min-w-0 mr-4 shrink"
                                :model-value="timeEntry.description"
                                @changed="updateTimeEntryDescription"></TimeEntryDescriptionInput>
                            <BreakLabel v-if="isBreak" class="pl-1.5 @lg:pl-3 pr-2 shrink-0" />
                            <span
                                v-if="isBreak && timeEntry.description"
                                class="min-w-0 mr-4 shrink truncate text-sm text-text-secondary">
                                {{ timeEntry.description }}
                            </span>
                            <BreakPlacementHintButton
                                v-if="showPlacementHint"
                                :fix-date="breakFixDate"
                                :fix-in-calendar="fixInCalendar" />
                            <TimeTrackerProjectTaskDropdown
                                v-if="!isBreak"
                                class="min-w-0 shrink"
                                :create-project
                                :create-client
                                :can-create-project
                                :clients
                                :projects="projects"
                                :tasks="tasks"
                                :project="timeEntry.project_id"
                                :currency="currency"
                                :organization-billable-rate="organizationBillableRate"
                                :enable-estimated-time
                                :task="timeEntry.task_id"
                                @changed="updateProjectAndTask"></TimeTrackerProjectTaskDropdown>
                        </fieldset>
                        <div class="hidden @lg:flex items-center space-x-1 @lg:space-x-2 shrink-0">
                            <div v-if="showMember && members" class="text-sm px-2">
                                {{ memberName }}
                            </div>
                            <fieldset
                                :disabled="locked"
                                class="flex items-center space-x-1 @lg:space-x-2 m-0 p-0 border-0">
                                <TimeEntryRowTagDropdown
                                    v-if="!isBreak"
                                    :create-tag
                                    :tags="tags"
                                    :model-value="timeEntry.tags"
                                    @changed="updateTimeEntryTags"></TimeEntryRowTagDropdown>
                                <BillableToggleButton
                                    v-if="!isBreak"
                                    :model-value="timeEntry.billable"
                                    :not-counted-reason="billableNotCounted"
                                    size="small"
                                    faded
                                    @changed="updateTimeEntryBillable"></BillableToggleButton>
                                <div class="flex-1">
                                    <TimeEntryRangeSelector
                                        :start="timeEntry.start"
                                        :end="timeEntry.end"
                                        :show-date
                                        @changed="updateStartEndTime"></TimeEntryRangeSelector>
                                </div>
                                <TimeEntryRowDurationInput
                                    :start="timeEntry.start"
                                    :end="timeEntry.end"
                                    :is-report="props.isReport"
                                    @changed="updateStartEndTime"></TimeEntryRowDurationInput>
                            </fieldset>
                            <TimeTrackerStartStop
                                v-if="canRecreate"
                                :active="isRunning"
                                :label="startStopLabel"
                                variant="secondary"
                                class="opacity-60 flex focus-visible:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100"
                                @changed="onStartStopClick"></TimeTrackerStartStop>
                            <Hint v-if="locked" :text="lockedHint">
                                <span
                                    tabindex="0"
                                    data-testid="time_entry_locked"
                                    :aria-label="lockedHint"
                                    class="flex h-8 w-8 items-center justify-center rounded-full text-icon-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                    <LockClosedIcon class="h-4 w-4" aria-hidden="true" />
                                </span>
                            </Hint>
                            <TimeEntryMoreOptionsDropdown
                                v-else
                                :show-duplicate="canRecreate"
                                @edit="handleEdit"
                                @duplicate="duplicateTimeEntry"
                                @delete="deleteTimeEntry"></TimeEntryMoreOptionsDropdown>
                        </div>
                        <!-- Mobile layout -->
                        <div class="@lg:hidden">
                            <!-- First row: description + duration -->
                            <fieldset
                                :disabled="locked"
                                class="flex items-center justify-between min-w-0 m-0 p-0 border-0">
                                <TimeEntryDescriptionInput
                                    v-if="!isBreak"
                                    class="min-w-0 flex-1"
                                    :model-value="timeEntry.description"
                                    @changed="
                                        updateTimeEntryDescription
                                    "></TimeEntryDescriptionInput>
                                <span
                                    v-else
                                    class="min-w-0 flex-1 truncate text-sm text-text-secondary pl-1.5">
                                    {{ timeEntry.description }}
                                </span>
                                <TimeEntryRowDurationInput
                                    :start="timeEntry.start"
                                    :end="timeEntry.end"
                                    :is-report="props.isReport"
                                    @changed="updateStartEndTime"></TimeEntryRowDurationInput>
                            </fieldset>
                            <!-- Second row: project/task - tags - billable - start - more -->
                            <div class="flex items-center justify-between mt-1">
                                <BreakLabel v-if="isBreak" class="pl-1.5 pr-2 min-w-0" />
                                <fieldset
                                    v-else
                                    :disabled="locked"
                                    class="min-w-0 m-0 p-0 border-0">
                                    <TimeTrackerProjectTaskDropdown
                                        class="min-w-0"
                                        :create-project
                                        :create-client
                                        :can-create-project
                                        :clients
                                        :projects="projects"
                                        :tasks="tasks"
                                        :project="timeEntry.project_id"
                                        :currency="currency"
                                        :organization-billable-rate="organizationBillableRate"
                                        :enable-estimated-time
                                        :task="timeEntry.task_id"
                                        @changed="
                                            updateProjectAndTask
                                        "></TimeTrackerProjectTaskDropdown>
                                </fieldset>
                                <div class="flex items-center shrink-0">
                                    <fieldset
                                        :disabled="locked"
                                        class="flex items-center m-0 p-0 border-0">
                                        <TimeEntryRowTagDropdown
                                            v-if="!isBreak"
                                            :create-tag
                                            :tags="tags"
                                            :model-value="timeEntry.tags"
                                            compact
                                            @changed="
                                                updateTimeEntryTags
                                            "></TimeEntryRowTagDropdown>
                                        <BillableToggleButton
                                            v-if="!isBreak"
                                            :model-value="timeEntry.billable"
                                            :not-counted-reason="billableNotCounted"
                                            size="small"
                                            @changed="
                                                updateTimeEntryBillable
                                            "></BillableToggleButton>
                                    </fieldset>
                                    <TimeTrackerStartStop
                                        v-if="canRecreate"
                                        :active="isRunning"
                                        :label="startStopLabel"
                                        variant="secondary"
                                        class="ml-2"
                                        @changed="onStartStopClick"></TimeTrackerStartStop>
                                    <Hint v-if="locked" :text="lockedHint">
                                        <LockClosedIcon
                                            class="ml-2 h-4 w-4 text-icon-default"
                                            :aria-label="lockedHint" />
                                    </Hint>
                                    <TimeEntryMoreOptionsDropdown
                                        v-else
                                        :show-duplicate="canRecreate"
                                        @edit="handleEdit"
                                        @duplicate="duplicateTimeEntry"
                                        @delete="deleteTimeEntry"></TimeEntryMoreOptionsDropdown>
                                </div>
                            </div>
                        </div>
                    </div>
                </MainContainer>
            </div>
        </ContextMenuTrigger>
        <ContextMenuContent class="min-w-[160px]">
            <ContextMenuItem v-if="canRecreate" class="space-x-3" @select="onStartStopClick()">
                <PlayIcon class="w-4 h-4 text-icon-default" />
                <span>{{ isRunning ? 'Stop' : 'Continue' }}</span>
            </ContextMenuItem>
            <template v-if="locked">
                <ContextMenuSeparator v-if="canRecreate" />
                <ContextMenuItem disabled class="space-x-3 max-w-[260px] whitespace-normal">
                    <LockClosedIcon class="w-4 h-4 shrink-0 text-icon-default" />
                    <span>{{ lockedHint }}</span>
                </ContextMenuItem>
            </template>
            <template v-else>
                <ContextMenuItem class="space-x-3" @select="handleEdit()">
                    <PencilIcon class="w-4 h-4 text-icon-default" />
                    <span>Edit</span>
                </ContextMenuItem>
                <ContextMenuItem
                    v-if="canRecreate"
                    class="space-x-3"
                    @select="duplicateTimeEntry?.()">
                    <DocumentDuplicateIcon class="w-4 h-4 text-icon-default" />
                    <span>Duplicate</span>
                </ContextMenuItem>
                <ContextMenuSeparator />
                <ContextMenuItem class="space-x-3 text-destructive" @select="deleteTimeEntry()">
                    <TrashIcon class="w-4 h-4 text-icon-default" />
                    <span>Delete</span>
                </ContextMenuItem>
            </template>
        </ContextMenuContent>
    </ContextMenu>

    <TimeEntryEditModal
        v-if="showEditModal"
        v-model:show="showEditModal"
        :time-entry="timeEntry"
        :enable-estimated-time="enableEstimatedTime"
        :update-time-entry="handleUpdateTimeEntry"
        :delete-time-entry="handleDeleteTimeEntry"
        :create-client="createClient"
        :create-project="createProject"
        :create-tag="createTag"
        :tags="tags"
        :projects="projects"
        :tasks="tasks"
        :clients="clients"
        :currency="currency"
        :organization-billable-rate="organizationBillableRate"
        :can-create-project="canCreateProject" />
</template>

<style scoped></style>
