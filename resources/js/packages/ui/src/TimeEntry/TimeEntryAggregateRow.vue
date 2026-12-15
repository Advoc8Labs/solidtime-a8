<script setup lang="ts">
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import TimeTrackerStartStop from '../TimeTrackerStartStop.vue';
import type {
    CreateClientBody,
    CreateProjectBody,
    Project,
    Tag,
    Task,
    TimeEntry,
    Client,
    Organization,
} from '@/packages/api/src';
import TimeEntryDescriptionInput from '@/packages/ui/src/TimeEntry/TimeEntryDescriptionInput.vue';
import TimeEntryRowTagDropdown from '@/packages/ui/src/TimeEntry/TimeEntryRowTagDropdown.vue';
import TimeEntryMoreOptionsDropdown from '@/packages/ui/src/TimeEntry/TimeEntryMoreOptionsDropdown.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import BillableToggleButton from '@/packages/ui/src/Input/BillableToggleButton.vue';
import { billableNotCountedReason } from '@/packages/ui/src/utils/billableNotCountedReason';
import { ref, inject, computed, type ComputedRef } from 'vue';
import {
    formatHumanReadableDuration,
    formatStartEnd,
    getLocalizedDayJs,
} from '@/packages/ui/src/utils/time';
import TimeEntryRow from '@/packages/ui/src/TimeEntry/TimeEntryRow.vue';
import GroupedItemsCountButton from '@/packages/ui/src/GroupedItemsCountButton.vue';
import type { TimeEntriesGroupedByType } from '@/types/time-entries';
import {
    findMisplacedBreak,
    type BreakPlacementHint,
} from '@/packages/ui/src/utils/breakPlacement';
import {
    Checkbox,
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuTrigger,
} from '@/packages/ui/src';
import { PlayIcon, TrashIcon } from '@heroicons/vue/20/solid';
import BreakLabel from '@/packages/ui/src/TimeEntry/BreakLabel.vue';
import BreakPlacementHintButton from '@/packages/ui/src/TimeEntry/BreakPlacementHintButton.vue';
import { useBreaksEnabled } from '@/packages/ui/src/utils/useBreaksEnabled';
import { twMerge } from 'tailwind-merge';
import { LockClosedIcon } from '@heroicons/vue/16/solid';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import ConfirmActionDialog from '@/packages/ui/src/TimeEntry/ConfirmActionDialog.vue';
import {
    deleteConfirmTitle,
    deleteGroupLabel,
    lockedDayHint,
    needsDeleteConfirmation,
    type LockedDayStatus,
} from '@/packages/ui/src/TimeEntry/timeEntryActions';
const props = defineProps<{
    timeEntry: TimeEntriesGroupedByType;
    projects: Project[];
    tasks: Task[];
    tags: Tag[];
    clients: Client[];
    createTag: (name: string) => Promise<Tag | undefined>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    onStartStopClick: (timeEntry: TimeEntry) => void;
    duplicateTimeEntry: (timeEntry: TimeEntry) => void;
    updateTimeEntries: (ids: string[], changes: Partial<TimeEntry>) => void;
    updateTimeEntry: (timeEntry: TimeEntry) => void;
    deleteTimeEntries: (timeEntries: TimeEntry[]) => void;
    currency: string;
    organizationBillableRate: number | null;
    selectedTimeEntries: TimeEntry[];
    enableEstimatedTime: boolean;
    canCreateProject: boolean;
    breakPlacementHints?: Record<string, BreakPlacementHint | null>;
    fixInCalendar?: (date: string) => void;
    /** A8: another timer runs, so starting this one stops it (said in the button's tooltip) */
    timerRunning?: boolean;
    /** A8: the day is submitted or approved on the Timesheet, so the entries are read-only */
    lockedStatus?: LockedDayStatus | null;
}>();
const emit = defineEmits<{
    selected: [TimeEntry[]];
    unselected: [TimeEntry[]];
}>();

const organization = inject<ComputedRef<Organization>>('organization');
const breaksEnabled = useBreaksEnabled();
const billableNotCounted = computed(() =>
    billableNotCountedReason(props.timeEntry, props.projects, props.tasks)
);

// Continue creates a new entry of the same type, which the server rejects
// for breaks when breaks are disabled for the organization
const canRecreate = computed(() => props.timeEntry.type !== 'break' || breaksEnabled.value);

// Grouped breaks collapse into a single summary row, so surface the placement
// warning if any entry in the group is misplaced. All grouped entries share the
// same day, so the first misplaced one supplies the calendar navigation date.
const misplacedBreakEntry = computed<TimeEntry | null>(() =>
    findMisplacedBreak(props.timeEntry.timeEntries, props.breakPlacementHints ?? {})
);
const showPlacementHint = computed(
    () => props.timeEntry.type === 'break' && misplacedBreakEntry.value !== null
);
const breakFixDate = computed(() =>
    misplacedBreakEntry.value
        ? getLocalizedDayJs(misplacedBreakEntry.value.start).format('YYYY-MM-DD')
        : ''
);

function updateTimeEntryDescription(description: string) {
    props.updateTimeEntries(
        props.timeEntry.timeEntries.map((timeEntry: TimeEntry) => timeEntry.id),
        { description: description }
    );
}

function updateTimeEntryTags(tags: string[]) {
    props.updateTimeEntries(
        props.timeEntry.timeEntries.map((timeEntry: TimeEntry) => timeEntry.id),
        { tags: tags }
    );
}

function updateTimeEntryBillable(billable: boolean) {
    props.updateTimeEntries(
        props.timeEntry.timeEntries.map((timeEntry: TimeEntry) => timeEntry.id),
        { billable: billable }
    );
}

function updateProjectAndTask(projectId: string, taskId: string) {
    props.updateTimeEntries(
        props.timeEntry.timeEntries.map((timeEntry: TimeEntry) => timeEntry.id),
        { project_id: projectId, task_id: taskId }
    );
}

const expanded = ref(false);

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

const entryCount = computed(() => props.timeEntry.timeEntries.length);
const deleteLabel = computed(() => deleteGroupLabel(entryCount.value));
const groupToggleLabel = computed(
    () => `${entryCount.value} similar entries: ${expanded.value ? 'hide' : 'show'}`
);

// A8: deleting every entry of the group asks first; it can't be undone
const showDeleteConfirm = ref(false);
function requestDeleteGroup() {
    if (needsDeleteConfirmation(entryCount.value)) {
        showDeleteConfirm.value = true;
    } else {
        props.deleteTimeEntries(props.timeEntry.timeEntries);
    }
}

function onSelectChange(checked: boolean) {
    if (checked) {
        emit('selected', [...props.timeEntry.timeEntries]);
    } else {
        emit('unselected', [...props.timeEntry.timeEntries]);
    }
}
</script>

<template>
    <ContextMenu>
        <ContextMenuTrigger as-child>
            <div
                class="border-b border-default-background-separator bg-row-background min-w-0 transition"
                data-testid="time_entry_row">
                <MainContainer class="min-w-0">
                    <div class="@xl:flex py-2 items-center min-w-0 justify-between group">
                        <!-- Desktop layout -->
                        <div class="hidden @lg:flex space-x-3 items-center min-w-0">
                            <Checkbox
                                :checked="
                                    timeEntry.timeEntries.every((aggregateTimeEntry: TimeEntry) =>
                                        selectedTimeEntries.includes(aggregateTimeEntry)
                                    )
                                "
                                :disabled="locked"
                                @update:checked="onSelectChange" />
                            <div class="flex items-center min-w-0">
                                <GroupedItemsCountButton
                                    :expanded="expanded"
                                    :label="groupToggleLabel"
                                    @click="expanded = !expanded">
                                    {{ timeEntry?.timeEntries?.length }}
                                </GroupedItemsCountButton>
                                <fieldset
                                    v-if="timeEntry.type !== 'break'"
                                    :disabled="locked"
                                    class="min-w-0 mr-4 shrink m-0 p-0 border-0">
                                    <TimeEntryDescriptionInput
                                        :model-value="timeEntry.description"
                                        @changed="
                                            updateTimeEntryDescription
                                        "></TimeEntryDescriptionInput>
                                </fieldset>
                                <BreakLabel
                                    v-if="timeEntry.type === 'break'"
                                    class="px-2 shrink-0" />
                                <span
                                    v-if="timeEntry.type === 'break' && timeEntry.description"
                                    class="min-w-0 mr-4 shrink truncate text-sm text-text-secondary">
                                    {{ timeEntry.description }}
                                </span>
                                <BreakPlacementHintButton
                                    v-if="showPlacementHint"
                                    :fix-date="breakFixDate"
                                    :fix-in-calendar="fixInCalendar" />
                                <fieldset
                                    v-if="timeEntry.type !== 'break'"
                                    :disabled="locked"
                                    class="min-w-0 shrink m-0 p-0 border-0">
                                    <TimeTrackerProjectTaskDropdown
                                        class="min-w-0 shrink"
                                        :clients
                                        :create-project
                                        :create-client
                                        :can-create-project
                                        :projects="projects"
                                        :tasks="tasks"
                                        :project="timeEntry.project_id"
                                        :enable-estimated-time
                                        :currency="currency"
                                        :organization-billable-rate="organizationBillableRate"
                                        :task="timeEntry.task_id"
                                        @changed="
                                            updateProjectAndTask
                                        "></TimeTrackerProjectTaskDropdown>
                                </fieldset>
                            </div>
                        </div>
                        <div
                            class="hidden @lg:flex items-center font-medium space-x-1 @lg:space-x-2 shrink-0">
                            <fieldset
                                v-if="timeEntry.type !== 'break'"
                                :disabled="locked"
                                class="flex items-center space-x-1 @lg:space-x-2 m-0 p-0 border-0">
                                <TimeEntryRowTagDropdown
                                    :create-tag
                                    :tags="tags"
                                    :model-value="timeEntry.tags"
                                    @changed="updateTimeEntryTags"></TimeEntryRowTagDropdown>
                                <BillableToggleButton
                                    :model-value="timeEntry.billable"
                                    :not-counted-reason="billableNotCounted"
                                    size="small"
                                    faded
                                    @changed="updateTimeEntryBillable"></BillableToggleButton>
                            </fieldset>
                            <div class="flex-1">
                                <button
                                    :class="
                                        twMerge(
                                            'text-text-secondary px-1 py-1.5 bg-transparent text-center hover:bg-card-background rounded-lg border border-transparent hover:border-card-border text-sm font-medium focus-visible:outline-none focus:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:bg-tertiary',
                                            organization?.time_format === '12-hours'
                                                ? 'w-[160px]'
                                                : 'w-[100px]'
                                        )
                                    "
                                    @click="expanded = !expanded">
                                    {{
                                        formatStartEnd(
                                            timeEntry.start,
                                            timeEntry.end,
                                            organization?.time_format
                                        )
                                    }}
                                </button>
                            </div>
                            <button
                                class="text-text-primary !mr-2 min-w-[80px] px-1.5 py-1.5 bg-transparent text-right hover:bg-card-background rounded-lg border border-transparent hover:border-card-border text-sm font-medium focus-visible:outline-none focus:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:bg-tertiary"
                                @click="expanded = !expanded">
                                {{
                                    formatHumanReadableDuration(
                                        timeEntry.duration ?? 0,
                                        organization?.interval_format,
                                        organization?.number_format
                                    )
                                }}
                            </button>

                            <TimeTrackerStartStop
                                v-if="canRecreate"
                                :active="isRunning"
                                :label="startStopLabel"
                                variant="secondary"
                                class="opacity-60 flex group-hover:opacity-100 focus-visible:opacity-100 [@media(hover:none)]:opacity-100"
                                @changed="onStartStopClick(timeEntry)"></TimeTrackerStartStop>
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
                                :show-edit="false"
                                :show-duplicate="false"
                                :delete-label="deleteLabel"
                                @delete="requestDeleteGroup"></TimeEntryMoreOptionsDropdown>
                        </div>
                        <!-- Mobile layout -->
                        <div class="@lg:hidden">
                            <!-- First row: count + description + duration -->
                            <div class="flex items-center justify-between min-w-0">
                                <div class="flex items-center min-w-0 flex-1">
                                    <GroupedItemsCountButton
                                        :expanded="expanded"
                                        :label="groupToggleLabel"
                                        @click="expanded = !expanded">
                                        {{ timeEntry?.timeEntries?.length }}
                                    </GroupedItemsCountButton>
                                    <fieldset
                                        :disabled="locked"
                                        class="min-w-0 flex-1 m-0 p-0 border-0">
                                        <TimeEntryDescriptionInput
                                            :model-value="timeEntry.description"
                                            @changed="
                                                updateTimeEntryDescription
                                            "></TimeEntryDescriptionInput>
                                    </fieldset>
                                </div>
                                <button
                                    class="text-text-primary min-w-[80px] px-1.5 py-1.5 bg-transparent text-right hover:bg-card-background rounded-lg border border-transparent hover:border-card-border text-sm font-medium focus-visible:outline-none focus:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:bg-tertiary"
                                    @click="expanded = !expanded">
                                    {{
                                        formatHumanReadableDuration(
                                            timeEntry.duration ?? 0,
                                            organization?.interval_format,
                                            organization?.number_format
                                        )
                                    }}
                                </button>
                            </div>
                            <!-- Second row: project/task - tags - billable - start - more -->
                            <div class="flex items-center justify-between mt-1">
                                <div
                                    v-if="timeEntry.type === 'break'"
                                    class="flex items-center min-w-0">
                                    <BreakLabel class="px-2 min-w-0" />
                                    <BreakPlacementHintButton
                                        v-if="showPlacementHint"
                                        :fix-date="breakFixDate"
                                        :fix-in-calendar="fixInCalendar" />
                                </div>
                                <fieldset
                                    v-else
                                    :disabled="locked"
                                    class="min-w-0 m-0 p-0 border-0">
                                    <TimeTrackerProjectTaskDropdown
                                        class="min-w-0"
                                        :clients
                                        :create-project
                                        :create-client
                                        :can-create-project
                                        :projects="projects"
                                        :tasks="tasks"
                                        :project="timeEntry.project_id"
                                        :enable-estimated-time
                                        :currency="currency"
                                        :organization-billable-rate="organizationBillableRate"
                                        :task="timeEntry.task_id"
                                        @changed="
                                            updateProjectAndTask
                                        "></TimeTrackerProjectTaskDropdown>
                                </fieldset>
                                <div class="flex items-center shrink-0">
                                    <fieldset
                                        v-if="timeEntry.type !== 'break'"
                                        :disabled="locked"
                                        class="flex items-center m-0 p-0 border-0">
                                        <TimeEntryRowTagDropdown
                                            :create-tag
                                            :tags="tags"
                                            :model-value="timeEntry.tags"
                                            compact
                                            @changed="
                                                updateTimeEntryTags
                                            "></TimeEntryRowTagDropdown>
                                        <BillableToggleButton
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
                                        @changed="
                                            onStartStopClick(timeEntry)
                                        "></TimeTrackerStartStop>
                                    <Hint v-if="locked" :text="lockedHint">
                                        <LockClosedIcon
                                            class="ml-2 h-4 w-4 text-icon-default"
                                            :aria-label="lockedHint" />
                                    </Hint>
                                    <TimeEntryMoreOptionsDropdown
                                        v-else
                                        :show-edit="false"
                                        :show-duplicate="false"
                                        :delete-label="deleteLabel"
                                        @delete="requestDeleteGroup"></TimeEntryMoreOptionsDropdown>
                                </div>
                            </div>
                        </div>
                    </div>
                </MainContainer>
                <div
                    v-if="expanded"
                    class="w-full border-t border-default-background-separator bg-black/5 dark:bg-black/15">
                    <TimeEntryRow
                        v-for="subEntry in timeEntry.timeEntries"
                        :key="subEntry.id"
                        :projects="projects"
                        :enable-estimated-time
                        :can-create-project
                        :tasks="tasks"
                        :selected="
                            !!selectedTimeEntries.find(
                                (filterEntry: TimeEntry) => filterEntry.id === subEntry.id
                            )
                        "
                        :create-client
                        :clients
                        :create-project
                        :organization-billable-rate="organizationBillableRate"
                        :tags="tags"
                        indent
                        :update-time-entry="(timeEntry: TimeEntry) => updateTimeEntry(timeEntry)"
                        :on-start-stop-click="() => onStartStopClick(subEntry)"
                        :delete-time-entry="() => deleteTimeEntries([subEntry])"
                        :duplicate-time-entry="() => duplicateTimeEntry(subEntry)"
                        :currency="currency"
                        :create-tag
                        :placement-hint="breakPlacementHints?.[subEntry.id] ?? null"
                        :fix-in-calendar="fixInCalendar"
                        :timer-running="timerRunning"
                        :locked-status="lockedStatus"
                        :time-entry="subEntry"
                        @selected="emit('selected', [subEntry])"
                        @unselected="emit('unselected', [subEntry])"></TimeEntryRow>
                </div>
            </div>
        </ContextMenuTrigger>
        <ContextMenuContent class="min-w-[160px]">
            <ContextMenuItem
                v-if="canRecreate"
                class="space-x-3"
                @select="onStartStopClick(timeEntry.timeEntries[0]!)">
                <PlayIcon class="w-4 h-4 text-icon-default" />
                <span>Continue</span>
            </ContextMenuItem>
            <ContextMenuSeparator v-if="canRecreate" />
            <ContextMenuItem
                v-if="locked"
                disabled
                class="space-x-3 max-w-[260px] whitespace-normal">
                <LockClosedIcon class="w-4 h-4 shrink-0 text-icon-default" />
                <span>{{ lockedHint }}</span>
            </ContextMenuItem>
            <ContextMenuItem v-else class="space-x-3 text-destructive" @select="requestDeleteGroup">
                <TrashIcon class="w-4 h-4 text-icon-default" />
                <span>{{ deleteLabel }}</span>
            </ContextMenuItem>
        </ContextMenuContent>
    </ContextMenu>
    <ConfirmActionDialog
        v-model:open="showDeleteConfirm"
        :title="deleteConfirmTitle(entryCount)"
        description="This can't be undone."
        @confirm="deleteTimeEntries(timeEntry.timeEntries)" />
</template>

<style scoped></style>
