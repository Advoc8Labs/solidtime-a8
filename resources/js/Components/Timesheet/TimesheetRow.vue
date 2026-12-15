<script setup lang="ts">
import { computed, inject, type ComputedRef } from 'vue';
import { useBreaksEnabled } from '@/packages/ui/src/utils/useBreaksEnabled';
import { XMarkIcon } from '@heroicons/vue/16/solid';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import { Coffee } from '@lucide/vue';
import TimesheetCell from './TimesheetCell.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import TimeEntryRowTagDropdown from '@/packages/ui/src/TimeEntry/TimeEntryRowTagDropdown.vue';
import BillableToggleButton from '@/packages/ui/src/Input/BillableToggleButton.vue';
import { billableNotCountedReason } from '@/packages/ui/src/utils/billableNotCountedReason';
import type {
    CreateClientBody,
    CreateProjectBody,
    Project,
    Task,
    Client,
    Tag,
    Organization,
} from '@/packages/api/src';
import type { TimesheetRow, TimesheetRowKey } from '@/utils/useTimesheetGrid';
import {
    makeCellStatusKey,
    type CellSaveStatus,
} from '@/utils/timesheet/useTimesheetCellMutations';
import { IconButton } from '@/packages/ui/src/Buttons';

const organization = inject<ComputedRef<Organization>>('organization');
const breaksEnabled = useBreaksEnabled();

const props = defineProps<{
    row: TimesheetRow;
    weekDays: string[];
    todayDate: string;
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    tags: Tag[];
    currency: string;
    canCreateProject: boolean;
    enableEstimatedTime: boolean;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    createTag: (name: string) => Promise<Tag | undefined>;
    formatDuration: (seconds: number) => string;
    cellStatuses: Record<string, CellSaveStatus>;
    cellPendingSeconds: Record<string, number>;
    // Fork: dates (YYYY-MM-DD) whose cells are locked, with the reason shown on hover
    lockedDays?: Record<string, string>;
}>();

const emit = defineEmits<{
    removeRow: [key: TimesheetRowKey];
    cellUpdate: [dayIndex: number, newSeconds: number];
    projectTaskChange: [projectId: string | null, taskId: string | null];
    billableChange: [billable: boolean];
    tagsChange: [tags: string[]];
}>();

const selectedProject = computed({
    get: () => props.row.projectId,
    set: (val) => emit('projectTaskChange', val, selectedTask.value),
});

const selectedTask = computed({
    get: () => props.row.taskId,
    set: (val) => emit('projectTaskChange', selectedProject.value, val),
});

// A8: the row's full name, for cell labels and the hint on a truncated project name
const projectName = computed(() =>
    props.row.projectId
        ? (props.projects.find((p) => p.id === props.row.projectId)?.name ?? 'Unknown project')
        : 'No Project'
);
const taskName = computed(() =>
    props.row.taskId ? (props.tasks.find((t) => t.id === props.row.taskId)?.name ?? null) : null
);
const clientName = computed(() => {
    const clientId = props.projects.find((p) => p.id === props.row.projectId)?.client_id;
    return clientId ? (props.clients.find((c) => c.id === clientId)?.name ?? null) : null;
});
const rowLabel = computed(() =>
    props.row.type === 'break'
        ? 'Break'
        : [projectName.value, taskName.value].filter(Boolean).join(' · ')
);
const rowFullName = computed(() =>
    clientName.value ? `${rowLabel.value} (${clientName.value})` : rowLabel.value
);

const rowTotalFormatted = computed(() => props.formatDuration(props.row.totalSeconds));
const billableNotCounted = computed(() =>
    billableNotCountedReason(
        { project_id: props.row.projectId, task_id: props.row.taskId },
        props.projects,
        props.tasks
    )
);

// A break row can survive after breaks are disabled (its entries are
// grandfathered). Those cells become read-only — creating/editing break time is
// rejected server-side — leaving the remove button as the only action.
const cellsReadonly = computed(() => props.row.type === 'break' && !breaksEnabled.value);

function hasRunningEntry(dayIndex: number): boolean {
    const cell = props.row.cells.get(dayIndex);
    if (!cell) return false;
    return cell.entries.some((e) => e.end === null);
}
</script>

<template>
    <div data-testid="timesheet_row" class="contents group">
        <!-- Project/Task column -->
        <div
            class="flex min-w-0 items-center gap-1 border-t border-default-background-separator bg-default-background pl-2 pr-2 py-2 md:sticky md:left-0 md:z-10 xl:pl-4 xl:pr-3">
            <div
                v-if="row.type === 'break'"
                class="flex flex-1 items-center gap-1.5 min-w-0 px-2 py-1 text-sm text-text-secondary">
                <Coffee class="w-4 h-4" />
                <span>Break</span>
            </div>
            <Hint v-else :text="rowFullName" :delay="500">
                <div class="flex-1 min-w-0" data-testid="timesheet_row_name">
                    <TimeTrackerProjectTaskDropdown
                        v-model:project="selectedProject"
                        v-model:task="selectedTask"
                        :projects="projects"
                        :tasks="tasks"
                        :clients="clients"
                        :currency="currency"
                        :can-create-project="canCreateProject"
                        :enable-estimated-time="enableEstimatedTime"
                        :create-project="createProject"
                        :create-client="createClient"
                        :organization-billable-rate="organization?.billable_rate ?? null"
                        :no-project-value="null"
                        variant="ghost"
                        size="sm"
                        class="w-full" />
                </div>
            </Hint>
            <div class="flex items-center gap-1 flex-shrink-0 ml-auto">
                <TimeEntryRowTagDropdown
                    v-if="row.type !== 'break'"
                    :create-tag="createTag"
                    :tags="tags"
                    :model-value="row.tags"
                    @changed="emit('tagsChange', $event)" />
                <BillableToggleButton
                    v-if="row.type !== 'break'"
                    :model-value="row.billable"
                    :not-counted-reason="billableNotCounted"
                    size="small"
                    faded
                    @changed="emit('billableChange', $event)" />
            </div>
        </div>

        <!-- Day cells -->
        <TimesheetCell
            v-for="(day, dayIndex) in weekDays"
            :key="day"
            :cell="row.cells.get(dayIndex)"
            :day-index="dayIndex"
            :date="day"
            :is-today="day === todayDate"
            :has-running-entry="hasRunningEntry(dayIndex)"
            :row-label="rowLabel"
            :readonly="cellsReadonly || !!lockedDays?.[day]"
            :readonly-reason="lockedDays?.[day]"
            :save-status="cellStatuses[makeCellStatusKey(row.key, dayIndex)]"
            :pending-seconds="cellPendingSeconds[makeCellStatusKey(row.key, dayIndex)]"
            @update="(seconds) => emit('cellUpdate', dayIndex, seconds)" />

        <!-- Row total -->
        <div
            data-testid="timesheet_row_total"
            class="flex items-center justify-end border-t border-default-background-separator pl-2 pr-2 py-3 text-sm font-medium text-text-primary whitespace-nowrap">
            {{ rowTotalFormatted }}
        </div>

        <!-- Remove action (the break row is permanent while breaks are enabled) -->
        <div
            class="flex items-center justify-center border-t border-default-background-separator pr-2 py-3">
            <!-- A8: revealed on row hover, but always reachable by keyboard and shown on touch -->
            <IconButton
                v-if="!(row.type === 'break' && breaksEnabled)"
                label="Remove row"
                class="h-6 w-6 flex-shrink-0 opacity-0 transition-opacity group-hover:opacity-100 group-focus-within:opacity-100 focus-visible:opacity-100 [@media(hover:none)]:opacity-100"
                @click="emit('removeRow', row.key)">
                <XMarkIcon class="h-3.5 w-3.5 text-icon-default" />
            </IconButton>
        </div>
    </div>
</template>
