<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { onKeyStroke, useMediaQuery } from '@vueuse/core';
import { LightBulbIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import { Button, IconButton } from '@/packages/ui/src/Buttons';
import { useBreaksEnabled } from '@/packages/ui/src/utils/useBreaksEnabled';
import AppLayout from '@/Layouts/AppLayout.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import TimesheetHeader from '@/Components/Timesheet/TimesheetHeader.vue';
import TimesheetGrid from '@/Components/Timesheet/TimesheetGrid.vue';
import TimesheetFooterActions from '@/Components/Timesheet/TimesheetFooterActions.vue';
import RemoveRowDialog from '@/Components/Timesheet/RemoveRowDialog.vue';
import BreakPlacementModal from '@/Components/Timesheet/BreakPlacementModal.vue';
import { useTimesheetQuery } from '@/utils/useTimesheetQuery';
import { useTimesheetGrid } from '@/utils/useTimesheetGrid';
import { useTimeEntriesMutations } from '@/utils/useTimeEntriesMutations';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useTasksQuery } from '@/utils/useTasksQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useTagsQuery } from '@/utils/useTagsQuery';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { useProjectsStore } from '@/utils/useProjects';
import { useClientsStore } from '@/utils/useClients';
import { useTagsStore } from '@/utils/useTags';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { getOrganizationCurrencyString } from '@/utils/money';
import { isAllowedToPerformPremiumAction } from '@/utils/billing';
import { canCreateProjects } from '@/utils/permissions';
import {
    formatHumanReadableDuration,
    getLocalizedDateFromTimestamp,
    getLocalizedDayJs,
} from '@/packages/ui/src/utils/time';
import { getBreakPlacementHint } from '@/packages/ui/src/utils/breakPlacement';
import { getDateRangeLabel } from '@/packages/ui/src/utils/dateRange';
import { useTimesheetWeek } from '@/utils/timesheet/useTimesheetWeek';
import { useTimesheetCellMutations } from '@/utils/timesheet/useTimesheetCellMutations';
import { useTimesheetRowMutations } from '@/utils/timesheet/useTimesheetRowMutations';
import { useTimesheetRowDeletion } from '@/utils/timesheet/useTimesheetRowDeletion';
import { useCopyLastWeek } from '@/utils/timesheet/useCopyLastWeek';
import { useCurrentTimeEntryStore } from '@/utils/useCurrentTimeEntry';
import TimesheetSubmitPopover from '@/Components/Timesheet/TimesheetSubmitPopover.vue';
import TimesheetReopenRequestDialog from '@/Components/Timesheet/TimesheetReopenRequestDialog.vue';
import TimesheetReturnedBanner from '@/Components/Timesheet/TimesheetReturnedBanner.vue';
import { canSubmitTimesheet, canUseTimeSuggestions } from '@/utils/permissions';
import {
    isTimesheetDayLocked,
    lockedReason,
    useMyTimesheetDaysQuery,
    useTimesheetSubmission,
} from '@/utils/timesheet/useTimesheetApproval';
import type {
    CreateClientBody,
    CreateProjectBody,
    Project,
    Client,
    Tag,
    TimesheetDay,
} from '@/packages/api/src';
import GoogleCalendarPanel, {
    type GoogleCalendarEvent,
} from '@/Components/GoogleCalendarPanel.vue';
import GoogleCalendarEventEntryModal from '@/Components/GoogleCalendarEventEntryModal.vue';
import TimeSuggestionsPanel from '@/Components/TimeSuggestionsPanel.vue';
import {
    useCalendarEventMatches,
    useTimeSuggestionPins,
    useTimeSuggestionsQuery,
} from '@/utils/useTimeSuggestions';
import type { PickedSuggestion } from '@/utils/timeSuggestions';
import { useNotificationsStore } from '@/utils/notification';
import { useQueryClient } from '@tanstack/vue-query';

// ── Week state ────────────────────────────────────────────────────
const {
    weekStart,
    weekEnd,
    weekDays,
    weekNumber,
    todayDate,
    goToPreviousWeek,
    goToNextWeek,
    goToCurrentWeek,
} = useTimesheetWeek();

// ── Data fetching ─────────────────────────────────────────────────
// The query fetches one padding day on each side of the week so that entries
// crossing midnight at the week edges are known to the break-placement solver.
const { data, isPending } = useTimesheetQuery(weekStart, weekEnd);
const allTimeEntries = computed(() => data.value?.data ?? []);
// The grid and week-scoped features only see entries starting in the visible week.
const timeEntries = computed(() => {
    const weekDaySet = new Set(weekDays.value);
    return allTimeEntries.value.filter((entry) =>
        weekDaySet.has(getLocalizedDateFromTimestamp(entry.start))
    );
});

const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const { tags } = useTagsQuery();
const { now: currentTimerNow } = storeToRefs(useCurrentTimeEntryStore());

const mutations = useTimeEntriesMutations();

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const breaksEnabled = useBreaksEnabled(organization);

// ── Grid computation ──────────────────────────────────────────────
const {
    rows,
    dayTotals,
    grandTotal,
    breakDayTotals,
    breakGrandTotal,
    addSlot,
    removeSlot,
    updateSlot,
    clearSlots,
} = useTimesheetGrid(timeEntries, weekDays, projects, tasks, currentTimerNow, breaksEnabled);

// Wipe slots on week navigation so the new week starts fresh — the
// grid's watcher will reseed from the newly fetched entries.
// flush: 'sync' so the wipe happens the moment weekStart is assigned, BEFORE
// the same flush recomputes `timeEntries` (it depends on weekDays) and lets
// the grid seed the new week — otherwise a cached (prefetched) week seeds
// first, gets wiped here, and nothing re-triggers the seeding afterwards.
watch(weekStart, () => clearSlots(), { flush: 'sync' });

// ── Formatters ────────────────────────────────────────────────────
const intervalFormat = computed(() => organization.value?.interval_format ?? 'hours-minutes');
const numberFormat = computed(() => organization.value?.number_format ?? 'point');

function formatDuration(seconds: number): string {
    if (seconds === 0) return '-';
    return formatHumanReadableDuration(seconds, intervalFormat.value, numberFormat.value);
}

const weekTotalFormatted = computed(() =>
    formatHumanReadableDuration(grandTotal.value, intervalFormat.value, numberFormat.value)
);

const weekRangeLabel = computed(() =>
    getDateRangeLabel(weekStart.value, weekStart.value.add(6, 'day'))
);

// ── Cell / row mutation handlers ──────────────────────────────────
const {
    handleCellUpdate,
    cellStatus,
    cellPendingSeconds,
    breakPlacementRequest,
    applyBreakPlacement,
    dismissBreakPlacement,
} = useTimesheetCellMutations(
    weekDays,
    allTimeEntries,
    rows,
    removeSlot,
    () => organization.value?.prevent_overlapping_time_entries ?? false
);

function breakPlanEntryLabel(id: string): string {
    const entry = allTimeEntries.value.find((e) => e.id === id);
    if (!entry) return '';
    if (entry.type === 'break') return 'Break';
    const project = projects.value.find((p) => p.id === entry.project_id);
    const task = tasks.value.find((t) => t.id === entry.task_id);
    return [project?.name ?? 'No Project', task?.name, entry.description]
        .filter((part): part is string => !!part)
        .join(' · ');
}

// Local dates (YYYY-MM-DD) that have a misplaced break. There is only one break
// row, so a flat set is enough — its cells show a warning for dates in the set.
const misplacedBreakDates = computed<Set<string>>(() => {
    const dates = new Set<string>();
    for (const entry of timeEntries.value) {
        if (entry.type !== 'break') continue;
        // Hint against the padded list so work just across midnight counts.
        if (getBreakPlacementHint(entry, allTimeEntries.value)?.misplaced) {
            dates.add(getLocalizedDayJs(entry.start).format('YYYY-MM-DD'));
        }
    }
    return dates;
});

const { handleRowIdentityChange, handleAddRow } = useTimesheetRowMutations(
    mutations,
    projects,
    rows,
    addSlot,
    updateSlot,
    removeSlot
);

const {
    showDeleteDialog,
    deleteRowEntryCount,
    deleteRowProjectName,
    requestRemoveRow,
    confirmDeleteRow,
} = useTimesheetRowDeletion(projects, mutations, removeSlot);

function handleRemoveRow(key: string) {
    const row = rows.value.find((r) => r.key === key);
    if (row) requestRemoveRow(row);
}

// ── Copy last week ────────────────────────────────────────────────
const { isCopyingLastWeek, copyLastWeekRows, copyLastWeekWithTime } = useCopyLastWeek(
    weekStart,
    weekDays,
    rows,
    timeEntries,
    addSlot,
    breaksEnabled,
    removeSlot
);
// The empty-week prompt in the grid offers Copy last week, so the footer only shows it once there are rows
const hasWorkRows = computed(() => rows.value.some((row) => row.type !== 'break'));

// ── Fork: approvals (submit, status per day, locked days) ────────
const { data: myTimesheet } = useMyTimesheetDaysQuery(() => weekDays.value[0]!);
const timesheetDays = computed<Record<string, TimesheetDay>>(() =>
    Object.fromEntries((myTimesheet.value?.days ?? []).map((day) => [day.date, day]))
);
const lockedDays = computed<Record<string, string>>(() =>
    Object.fromEntries(
        Object.values(timesheetDays.value)
            .filter((day) => isTimesheetDayLocked(day))
            .map((day) => [day.date, lockedReason(day)])
    )
);
const returnedDays = computed(() =>
    Object.values(timesheetDays.value).filter((day) => day.status === 'returned')
);
const {
    submit: submitDays,
    withdraw: withdrawDays,
    requestReopen: requestReopenDays,
} = useTimesheetSubmission();
const submissionBusy = computed(
    () =>
        submitDays.isPending.value ||
        withdrawDays.isPending.value ||
        requestReopenDays.isPending.value
);

// Approved days are locked: the member asks the approver to reopen them, with an optional note
const reopenRequestOpen = ref(false);
const reopenRequestDates = ref<string[]>([]);
function askToReopen(dates: string[]) {
    reopenRequestDates.value = dates;
    reopenRequestOpen.value = true;
}

// ── A8 time suggestions panel ─────────────────────────────────────
// Below 1600px the panel would squeeze the week off screen, so it becomes a "Suggestions" toggle
// that opens it over the right edge instead of taking a column.
const suggestionsInline = useMediaQuery('(min-width: 1600px)');
const suggestionsOpen = ref(false);
const suggestionsVisible = computed(() => suggestionsInline.value || suggestionsOpen.value);
const suggestionsToggle = ref<InstanceType<typeof Button> | null>(null);
const suggestionsPanel = ref<HTMLElement | null>(null);

// Opening moves focus into the panel, closing hands it back to the toggle
watch(suggestionsOpen, async (open) => {
    if (suggestionsInline.value) return;
    await nextTick();
    if (open) {
        suggestionsPanel.value?.querySelector<HTMLElement>('button')?.focus();
    } else {
        (suggestionsToggle.value?.$el as HTMLElement | undefined)?.focus();
    }
});
watch(suggestionsInline, (inline) => {
    if (inline) suggestionsOpen.value = false;
});
onKeyStroke('Escape', (event) => {
    if (suggestionsOpen.value && !suggestionsInline.value && !event.defaultPrevented) {
        suggestionsOpen.value = false;
    }
});

const queryClient = useQueryClient();
const suggestionsDay = computed(() => weekStart.value.add(3, 'day').format('YYYY-MM-DD'));
const { lists: suggestionLists, isLoading: suggestionsLoading } =
    useTimeSuggestionsQuery(suggestionsDay);
const { pin, unpin, busy: pinBusy } = useTimeSuggestionPins();

// Picking a suggestion adds its row (project, task and, through the project, client)
function pickSuggestion(suggestion: PickedSuggestion) {
    const exists = rows.value.some(
        (row) =>
            row.type === 'work' &&
            row.projectId === suggestion.projectId &&
            row.taskId === suggestion.taskId &&
            row.tags.length === 0
    );
    if (exists) {
        useNotificationsStore().addNotification('success', "Already in this week's timesheet");
        return;
    }
    handleAddRow(suggestion.projectId, suggestion.taskId);
}

const googleEvents = ref<GoogleCalendarEvent[]>([]);
const googleRefreshKey = ref(0);
const selectedGoogleEvent = ref<GoogleCalendarEvent>();
const showGoogleEntry = ref(false);
const {
    matches: googleEventMatches,
    isFetching: matchingGoogleEvents,
    refetch: refetchGoogleEventMatches,
} = useCalendarEventMatches(googleEvents);
async function selectGoogleEvent(event: GoogleCalendarEvent) {
    if (!googleEventMatches.value.has(event.key) && matchingGoogleEvents.value) {
        await refetchGoogleEventMatches();
    }
    selectedGoogleEvent.value = event;
    showGoogleEntry.value = true;
}
function onGoogleEventImported(imported: GoogleCalendarEvent) {
    googleEvents.value = googleEvents.value.filter((event) => event.key !== imported.key);
    googleRefreshKey.value++;
    queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    queryClient.invalidateQueries({ queryKey: ['timeSuggestions'] });
}

// ── Inline creation helpers (passed to TimesheetRow) ──────────────
async function createProject(project: CreateProjectBody): Promise<Project | undefined> {
    return await useProjectsStore().createProject(project);
}

async function createClient(body: CreateClientBody): Promise<Client | undefined> {
    return await useClientsStore().createClient(body);
}

async function createTag(name: string): Promise<Tag | undefined> {
    return await useTagsStore().createTag(name);
}
</script>

<template>
    <AppLayout title="Timesheet" data-testid="timesheet_view">
        <div class="flex items-start gap-6">
            <div class="min-w-0 flex-1 pt-5 lg:pt-8 pb-4 lg:pb-6">
                <TimesheetHeader
                    :week-number="weekNumber"
                    :range-label="weekRangeLabel"
                    :week-total-formatted="weekTotalFormatted"
                    @previous="goToPreviousWeek"
                    @next="goToNextWeek"
                    @current="goToCurrentWeek">
                    <template #actions>
                        <Button
                            v-if="canUseTimeSuggestions() && !suggestionsInline"
                            ref="suggestionsToggle"
                            variant="outline"
                            size="sm"
                            data-testid="timesheet_suggestions_toggle"
                            aria-controls="timesheet_suggestions_panel"
                            :aria-expanded="suggestionsOpen"
                            @click="suggestionsOpen = !suggestionsOpen">
                            <LightBulbIcon class="text-icon-default" />
                            Suggestions
                        </Button>
                        <TimesheetSubmitPopover
                            v-if="canSubmitTimesheet() && !isPending"
                            :week-days="weekDays"
                            :today-date="todayDate"
                            :day-totals="dayTotals"
                            :timesheet-days="timesheetDays"
                            :approver-name="myTimesheet?.approver_name ?? null"
                            :format-duration="formatDuration"
                            :busy="submissionBusy"
                            @submit="(dates) => submitDays.mutate(dates)"
                            @withdraw="(dates) => withdrawDays.mutate(dates)"
                            @request-reopen="askToReopen" />
                    </template>
                </TimesheetHeader>

                <TimesheetReturnedBanner v-if="returnedDays.length > 0" :days="returnedDays" />

                <TimesheetGrid
                    v-if="!isPending"
                    :rows="rows"
                    :week-days="weekDays"
                    :today-date="todayDate"
                    :day-totals="dayTotals"
                    :week-total-formatted="weekTotalFormatted"
                    :break-day-totals="breakDayTotals"
                    :break-grand-total="breakGrandTotal"
                    :projects="projects"
                    :tasks="tasks"
                    :clients="clients"
                    :tags="tags"
                    :currency="getOrganizationCurrencyString()"
                    :can-create-project="canCreateProjects()"
                    :enable-estimated-time="isAllowedToPerformPremiumAction()"
                    :create-project="createProject"
                    :create-client="createClient"
                    :create-tag="createTag"
                    :format-duration="formatDuration"
                    :cell-statuses="cellStatus"
                    :cell-pending-seconds="cellPendingSeconds"
                    :misplaced-break-dates="misplacedBreakDates"
                    :timesheet-days="timesheetDays"
                    :locked-days="lockedDays"
                    :copy-busy="isCopyingLastWeek"
                    @copy-rows="copyLastWeekRows"
                    @copy-with-time="copyLastWeekWithTime"
                    @remove-row="handleRemoveRow"
                    @cell-update="handleCellUpdate"
                    @project-task-change="
                        (row, projectId, taskId) =>
                            handleRowIdentityChange(row, { projectId, taskId })
                    "
                    @billable-change="(row, billable) => handleRowIdentityChange(row, { billable })"
                    @tags-change="(row, tags) => handleRowIdentityChange(row, { tags })"
                    @add-row="handleAddRow" />

                <div v-if="isPending" class="flex justify-center items-center py-12">
                    <LoadingSpinner />
                </div>
                <TimesheetFooterActions
                    v-else-if="hasWorkRows"
                    :busy="isCopyingLastWeek"
                    @copy-rows="copyLastWeekRows"
                    @copy-with-time="copyLastWeekWithTime" />
            </div>
            <!-- A8: a column from 1600px, an overlay opened by "Suggestions" below that. It stays
                 mounted either way so calendar events are matched before it is opened. -->
            <div
                v-if="canUseTimeSuggestions()"
                id="timesheet_suggestions_panel"
                ref="suggestionsPanel"
                :role="suggestionsInline ? undefined : 'dialog'"
                :aria-label="suggestionsInline ? undefined : 'Suggestions'"
                data-testid="timesheet_suggestions_panel"
                :class="[
                    'flex-col border-l border-default-background-separator',
                    suggestionsVisible ? 'flex' : 'hidden',
                    suggestionsInline
                        ? 'sticky top-0 max-h-screen w-72 shrink-0 pt-5 lg:pt-8'
                        : 'fixed inset-y-0 right-0 z-40 w-80 max-w-[90vw] bg-default-background pt-2 shadow-xl',
                ]">
                <div v-if="!suggestionsInline" class="flex items-center justify-between px-4 pb-1">
                    <span class="text-sm font-semibold text-text-primary">Suggestions</span>
                    <IconButton label="Close suggestions" @click="suggestionsOpen = false">
                        <XMarkIcon class="h-4 w-4 text-icon-default" />
                    </IconButton>
                </div>
                <GoogleCalendarPanel
                    :start="weekStart.utc().format('YYYY-MM-DDTHH:mm:ss[Z]')"
                    :end="weekEnd.utc().format('YYYY-MM-DDTHH:mm:ss[Z]')"
                    :refresh-key="googleRefreshKey"
                    @events="googleEvents = $event" />
                <TimeSuggestionsPanel
                    class="min-h-0 flex-1"
                    :lists="suggestionLists"
                    :loading="suggestionsLoading"
                    :pin-busy="pinBusy"
                    :calendar-events="googleEvents"
                    :calendar-matches="googleEventMatches"
                    :projects="projects"
                    :tasks="tasks"
                    :format-duration="formatDuration"
                    @pick="pickSuggestion"
                    @pick-event="selectGoogleEvent"
                    @pin="pin"
                    @unpin="unpin" />
            </div>
        </div>

        <GoogleCalendarEventEntryModal
            v-model:show="showGoogleEntry"
            :event="selectedGoogleEvent"
            :match="
                selectedGoogleEvent ? googleEventMatches.get(selectedGoogleEvent.key) : undefined
            "
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :tags="tags"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :currency="getOrganizationCurrencyString()"
            :can-create-project="canCreateProjects()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            @imported="onGoogleEventImported" />

        <RemoveRowDialog
            v-model:open="showDeleteDialog"
            :entry-count="deleteRowEntryCount"
            :project-name="deleteRowProjectName"
            @confirm="confirmDeleteRow" />

        <BreakPlacementModal
            :request="breakPlacementRequest"
            :apply="applyBreakPlacement"
            :entry-label="breakPlanEntryLabel"
            @cancel="dismissBreakPlacement" />
        <TimesheetReopenRequestDialog
            v-model:open="reopenRequestOpen"
            :dates="reopenRequestDates"
            :approver-name="myTimesheet?.approver_name ?? null"
            @confirm="
                (message) => requestReopenDays.mutate({ dates: reopenRequestDates, message })
            " />
    </AppLayout>
</template>
