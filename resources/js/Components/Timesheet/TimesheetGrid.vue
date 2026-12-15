<script setup lang="ts">
import { computed, inject, type ComputedRef } from 'vue';
import { Button } from '@/packages/ui/src/Buttons';
import { PlusIcon } from '@heroicons/vue/20/solid';
import { ExclamationTriangleIcon, ArrowRightIcon } from '@heroicons/vue/16/solid';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/packages/ui/src';
import { Link } from '@inertiajs/vue3';
import TimesheetRow from '@/Components/Timesheet/TimesheetRow.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type {
    Client,
    CreateClientBody,
    CreateProjectBody,
    Organization,
    Project,
    Tag,
    Task,
    TimesheetDay,
} from '@/packages/api/src';
import type { TimesheetRow as TimesheetRowType, TimesheetRowKey } from '@/utils/useTimesheetGrid';
import TimesheetDayStatusBadge from '@/Components/Timesheet/TimesheetDayStatusBadge.vue';
import TimesheetCopyLastWeekMenu from '@/Components/Timesheet/TimesheetCopyLastWeekMenu.vue';
import type { CellSaveStatus } from '@/utils/timesheet/useTimesheetCellMutations';
import { timesheetGridLayout } from '@/utils/timesheet/gridLayout';

const organization = inject<ComputedRef<Organization>>('organization');
const dayjs = getDayJsInstance();

const props = defineProps<{
    rows: TimesheetRowType[];
    weekDays: string[];
    todayDate: string;
    dayTotals: number[];
    weekTotalFormatted: string;
    breakDayTotals: number[];
    breakGrandTotal: number;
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
    misplacedBreakDates?: Set<string>;
    // Fork: approval status per date and the dates whose cells are locked
    timesheetDays?: Record<string, TimesheetDay>;
    lockedDays?: Record<string, string>;
    // A8: the empty week offers "Copy last week" next to "Add row"
    copyBusy?: boolean;
}>();

const emit = defineEmits<{
    (e: 'remove-row', key: TimesheetRowKey): void;
    (e: 'cell-update', row: TimesheetRowType, dayIndex: number, seconds: number): void;
    (
        e: 'project-task-change',
        row: TimesheetRowType,
        projectId: string | null,
        taskId: string | null
    ): void;
    (e: 'billable-change', row: TimesheetRowType, billable: boolean): void;
    (e: 'tags-change', row: TimesheetRowType, tags: string[]): void;
    (e: 'add-row', projectId: string | null, taskId: string | null): void;
    (e: 'copy-rows'): void;
    (e: 'copy-with-time'): void;
}>();

// A8: flexible columns so Mon–Sun fit on a 1280px screen (see gridLayout.ts)
const gridLayout = computed(() => timesheetGridLayout(props.weekDays));

// The break row is always there while breaks are on, so "empty" means no work rows
const isEmptyWeek = computed(() => !props.rows.some((row) => row.type !== 'break'));
</script>

<template>
    <div class="flow-root w-full overflow-x-auto" data-testid="timesheet_grid_scroller">
        <div class="min-w-full align-middle">
            <div
                data-testid="timesheet_grid"
                class="grid w-full border-y border-default-background-separator"
                :style="{
                    gridTemplateColumns: gridLayout.gridTemplateColumns,
                    minWidth: `${gridLayout.minWidthRem}rem`,
                }">
                <!-- Header row -->
                <div
                    class="bg-background dark:bg-secondary pl-5 pr-2 py-1 text-xs text-text-tertiary md:sticky md:left-0 md:z-10 xl:pl-7">
                    Project
                </div>
                <div
                    v-for="day in weekDays"
                    :key="day"
                    data-testid="timesheet_day_header"
                    class="min-w-0 bg-background dark:bg-secondary px-1 py-1 text-center">
                    <div
                        class="flex items-center justify-center gap-1 text-xs font-medium text-text-secondary">
                        <span>{{ dayjs(day).format('ddd D') }}</span>
                        <DropdownMenu v-if="misplacedBreakDates?.has(day)">
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    title="A break on this day does not align with your work entries"
                                    class="flex items-center justify-center shrink-0 rounded-full p-0.5 text-amber-500 hover:bg-amber-500/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                    <ExclamationTriangleIcon class="w-3.5 h-3.5" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent class="min-w-[240px]" align="start">
                                <div class="px-3 py-2 space-y-1.5">
                                    <p class="text-xs text-text-secondary">
                                        A break on this day is not directly between work entries.
                                    </p>
                                    <Link
                                        :href="`/calendar?date=${day}`"
                                        class="inline-flex items-center gap-1 text-sm font-medium text-accent-400 hover:underline">
                                        Fix in calendar
                                        <ArrowRightIcon class="w-3.5 h-3.5" />
                                    </Link>
                                </div>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                    <TimesheetDayStatusBadge
                        v-if="timesheetDays?.[day]"
                        :day="timesheetDays[day]"
                        class="mt-0.5" />
                </div>
                <div
                    class="bg-background dark:bg-secondary pl-2 pr-2 py-1 text-right text-xs text-text-tertiary">
                    Total
                </div>
                <div class="bg-background dark:bg-secondary"></div>

                <!-- Data rows (break row is pinned last) -->
                <TimesheetRow
                    v-for="row in rows"
                    :key="row.key"
                    :row="row"
                    :week-days="weekDays"
                    :today-date="todayDate"
                    :projects="projects"
                    :tasks="tasks"
                    :clients="clients"
                    :tags="tags"
                    :currency="currency"
                    :can-create-project="canCreateProject"
                    :enable-estimated-time="enableEstimatedTime"
                    :create-project="createProject"
                    :create-client="createClient"
                    :create-tag="createTag"
                    :format-duration="formatDuration"
                    :cell-statuses="cellStatuses"
                    :cell-pending-seconds="cellPendingSeconds"
                    :locked-days="lockedDays"
                    @remove-row="$emit('remove-row', $event)"
                    @cell-update="
                        (dayIndex, seconds) => $emit('cell-update', row, dayIndex, seconds)
                    "
                    @project-task-change="(pId, tId) => $emit('project-task-change', row, pId, tId)"
                    @billable-change="(billable) => $emit('billable-change', row, billable)"
                    @tags-change="(t) => $emit('tags-change', row, t)" />

                <!-- Add row. A8: an empty week says what to do and offers Copy last week too -->
                <div
                    class="col-span-full border-t border-default-background-separator pl-4 pr-4"
                    :class="isEmptyWeek ? 'py-5' : 'py-2'">
                    <p
                        v-if="isEmptyWeek"
                        data-testid="timesheet_empty_state"
                        class="mb-3 px-1 text-sm text-text-secondary">
                        No rows yet. Add a project row, or copy last week.
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <TimeTrackerProjectTaskDropdown
                            :project="null"
                            :task="null"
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
                            align="start"
                            @changed="
                                (p: string | null, t: string | null) => emit('add-row', p, t)
                            ">
                            <template #trigger>
                                <Button
                                    :variant="isEmptyWeek ? 'outline' : 'ghost'"
                                    size="sm"
                                    class="text-text-secondary">
                                    <PlusIcon class="h-4 w-4 mr-1 text-icon-default" />
                                    Add row
                                </Button>
                            </template>
                        </TimeTrackerProjectTaskDropdown>
                        <TimesheetCopyLastWeekMenu
                            v-if="isEmptyWeek"
                            variant="outline"
                            :busy="copyBusy ?? false"
                            @copy-rows="emit('copy-rows')"
                            @copy-with-time="emit('copy-with-time')" />
                    </div>
                </div>

                <!-- Totals row: worked time, with break time annotated below (calendar-style) -->
                <div
                    class="flex items-center border-t border-default-background-separator bg-background dark:bg-secondary pl-5 pr-2 py-1 text-xs text-text-tertiary md:sticky md:left-0 md:z-10 xl:pl-7">
                    Total
                </div>
                <div
                    v-for="(total, dayIndex) in dayTotals"
                    :key="dayIndex"
                    data-testid="timesheet_day_total"
                    :class="[
                        'flex min-w-0 flex-col items-center justify-center border-t border-default-background-separator bg-background dark:bg-secondary px-1 py-1 text-center text-xs font-medium leading-tight',
                        weekDays[dayIndex] === todayDate
                            ? 'text-text-primary'
                            : 'text-text-secondary',
                    ]">
                    <span
                        >{{ formatDuration(total)
                        }}<template v-if="total > 0 && (breakDayTotals[dayIndex] ?? 0) > 0">
                            work</template
                        ></span
                    >
                    <span
                        v-if="(breakDayTotals[dayIndex] ?? 0) > 0"
                        class="font-normal text-text-tertiary"
                        >{{ formatDuration(breakDayTotals[dayIndex] ?? 0) }} break</span
                    >
                </div>
                <div
                    class="flex flex-col items-end justify-center border-t border-default-background-separator bg-background dark:bg-secondary pl-2 pr-2 py-1 text-right text-xs font-semibold text-text-primary leading-tight">
                    <span
                        >{{ weekTotalFormatted
                        }}<template v-if="breakGrandTotal > 0"> work</template></span
                    >
                    <span v-if="breakGrandTotal > 0" class="font-normal text-text-tertiary"
                        >{{ formatDuration(breakGrandTotal) }} break</span
                    >
                </div>
                <div
                    class="border-t border-default-background-separator bg-background dark:bg-secondary"></div>
            </div>
        </div>
    </div>
</template>
