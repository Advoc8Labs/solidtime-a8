<script setup lang="ts">
import GoogleCalendarPanel, {
    type GoogleCalendarEvent,
} from '@/Components/GoogleCalendarPanel.vue';
import GoogleCalendarEventEntryModal from '@/Components/GoogleCalendarEventEntryModal.vue';
import TimeSuggestionsPanel from '@/Components/TimeSuggestionsPanel.vue';
import TimeEntryCreateModal from '@/packages/ui/src/TimeEntry/TimeEntryCreateModal.vue';
import type { CreateTimeEntryBody } from '@/packages/api/src';
import { useLocalStorage } from '@vueuse/core';
import { PanelRightClose, PanelRightOpen } from '@lucide/vue';
import {
    useCalendarEventMatches,
    useTimeSuggestionPins,
    useTimeSuggestionsQuery,
} from '@/utils/useTimeSuggestions';
import type { PickedSuggestion } from '@/utils/timeSuggestions';
import { canUseTimeSuggestions } from '@/utils/permissions';
import { formatHumanReadableDuration } from '@/packages/ui/src/utils/time';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useTimeEntriesCalendarQuery } from '@/utils/useTimeEntriesCalendarQuery';
import { useTimeEntriesMutations } from '@/utils/useTimeEntriesMutations';
import { computed, ref, onMounted } from 'vue';
import type { Dayjs } from 'dayjs';
import { useQueryClient } from '@tanstack/vue-query';
import {
    type Client,
    type CreateClientBody,
    type CreateProjectBody,
    type Project,
} from '@/packages/api/src';
import { TimeEntryCalendar } from '@/packages/ui/src';
import type { ActivityPeriod } from '@/packages/ui/src/FullCalendar/activityTypes';
import { isAllowedToPerformPremiumAction } from '@/utils/billing';
import { useTagsStore } from '@/utils/useTags';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useTasksQuery } from '@/utils/useTasksQuery';
import { useTagsQuery } from '@/utils/useTagsQuery';
import { useProjectsStore } from '@/utils/useProjects';
import { useClientsStore } from '@/utils/useClients';
import { getOrganizationCurrencyString } from '@/utils/money';
import { canCreateProjects } from '@/utils/permissions';
import { useCurrentTimeEntryStore } from '@/utils/useCurrentTimeEntry';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useTimeEntryActions } from '@/utils/useTimeEntryActions';
import { useLockedTimesheetDays } from '@/utils/useLockedTimesheetDays';

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const calendarStart = ref<Dayjs | undefined>(undefined);
const calendarEnd = ref<Dayjs | undefined>(undefined);

const googleEvents = ref<GoogleCalendarEvent[]>([]);
const selectedGoogleEvent = ref<GoogleCalendarEvent>();
const showGoogleEntry = ref(false);
const googleRefreshKey = ref(0);

// A8 time suggestions: the project and task to preselect for each event, and the suggestions panel
const {
    matches: googleEventMatches,
    isFetching: matchingGoogleEvents,
    refetch: refetchGoogleEventMatches,
} = useCalendarEventMatches(googleEvents);
async function selectGoogleEvent(event: GoogleCalendarEvent) {
    // Click, confirm, save: wait for a match that is still loading so it can be preselected
    if (!googleEventMatches.value.has(event.key) && matchingGoogleEvents.value) {
        await refetchGoogleEventMatches();
    }
    selectedGoogleEvent.value = event;
    showGoogleEntry.value = true;
}
function onGoogleEventImported(imported: GoogleCalendarEvent) {
    googleEvents.value = googleEvents.value.filter((event) => event.key !== imported.key);
    googleRefreshKey.value++;
    onRefresh();
    queryClient.invalidateQueries({ queryKey: ['timeSuggestions'] });
}

const showSuggestions = useLocalStorage('a8-calendar-suggestions-open', true);
const suggestionsDay = computed(() => {
    if (!calendarStart.value || !calendarEnd.value) return undefined;
    // The middle of the visible dates decides the week of the scheduled suggestions
    const middle = calendarStart.value.add(calendarEnd.value.diff(calendarStart.value) / 2, 'ms');
    return middle.format('YYYY-MM-DD');
});
const { lists: suggestionLists, isLoading: suggestionsLoading } =
    useTimeSuggestionsQuery(suggestionsDay);
const { pin, unpin, busy: pinBusy } = useTimeSuggestionPins();
const pickedSuggestion = ref<PickedSuggestion>();
const showSuggestionEntry = ref(false);
function pickSuggestion(suggestion: PickedSuggestion) {
    pickedSuggestion.value = suggestion;
    showSuggestionEntry.value = true;
}
async function createSuggestedTimeEntry(entry: Omit<CreateTimeEntryBody, 'member_id'>) {
    await createTimeEntryMutation(entry);
    queryClient.invalidateQueries({ queryKey: ['timeSuggestions'] });
}
function formatSuggestionDuration(seconds: number): string {
    return formatHumanReadableDuration(
        seconds,
        organization.value?.interval_format ?? 'hours-minutes',
        organization.value?.number_format ?? 'point'
    );
}

// Optional deep link (e.g. "Fix in calendar") that opens the calendar on a specific day
const initialDate = new URLSearchParams(window.location.search).get('date');

// Test-injectable activity periods (for E2E testing).
// These hooks are no-ops in production — they only take effect when test code
// explicitly sets window globals, so they are safe to ship.
const testActivityPeriods = ref<ActivityPeriod[]>([]);

onMounted(() => {
    (window as unknown as Record<string, unknown>).__TEST_SET_ACTIVITY_PERIODS__ = (
        data: ActivityPeriod[]
    ) => {
        testActivityPeriods.value = data;
    };

    const windowData = (window as unknown as Record<string, unknown>).__TEST_ACTIVITY_PERIODS__;
    if (Array.isArray(windowData)) {
        setTimeout(() => {
            testActivityPeriods.value = windowData;
        }, 2000);
    }
});

const { data: timeEntryResponse, isLoading: timeEntriesLoading } = useTimeEntriesCalendarQuery(
    calendarStart,
    calendarEnd
);

const currentTimeEntries = computed(() => {
    return timeEntryResponse?.value?.data || [];
});

const { createTimeEntry: createTimeEntryMutation, updateTimeEntry: updateTimeEntryMutation } =
    useTimeEntriesMutations();
const { deleteTimeEntries, discardRunningTimer } = useTimeEntryActions();

// A8: submitted and approved days of the visible range are read-only on the calendar
const lockedDays = useLockedTimesheetDays(() =>
    calendarStart.value && calendarEnd.value
        ? [
              calendarStart.value.format('YYYY-MM-DD'),
              calendarEnd.value.subtract(1, 'day').format('YYYY-MM-DD'),
          ]
        : []
);

// Wrap mutations to match expected Promise<void> return type
async function createTimeEntry(
    entry: Omit<import('@/packages/api/src').TimeEntry, 'id' | 'organization_id' | 'user_id'>
): Promise<void> {
    await createTimeEntryMutation(entry);
}

async function updateTimeEntry(entry: import('@/packages/api/src').TimeEntry): Promise<void> {
    await updateTimeEntryMutation(entry);
}

// A8: a deleted entry can be restored from the notification; the running timer is discarded
// (the calendar asks first)
async function deleteTimeEntry(timeEntryId: string): Promise<void> {
    const entry = currentTimeEntries.value.find((timeEntry) => timeEntry.id === timeEntryId);
    if (!entry) {
        return;
    }
    if (entry.end === null && useCurrentTimeEntryStore().currentTimeEntry.id === entry.id) {
        await discardRunningTimer();
        return;
    }
    await deleteTimeEntries([entry]);
}

async function createTag(name: string) {
    return await useTagsStore().createTag(name);
}

async function createProject(project: CreateProjectBody): Promise<Project | undefined> {
    return await useProjectsStore().createProject(project);
}

async function createClient(body: CreateClientBody): Promise<Client | undefined> {
    return await useClientsStore().createClient(body);
}

const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const { tags } = useTagsQuery();

const queryClient = useQueryClient();

function onDatesChange({ start, end }: { start: Dayjs; end: Dayjs }) {
    calendarStart.value = start;
    calendarEnd.value = end;
}

function onRefresh() {
    queryClient.invalidateQueries({
        queryKey: ['timeEntries'],
    });
    useCurrentTimeEntryStore().fetchCurrentTimeEntry();
}
</script>

<template>
    <AppLayout
        title="Calendar"
        data-testid="calendar_view"
        main-class="p-0 min-h-0 overflow-hidden flex flex-col">
        <GoogleCalendarPanel
            :start="calendarStart?.utc().format('YYYY-MM-DDTHH:mm:ss[Z]')"
            :end="calendarEnd?.utc().format('YYYY-MM-DDTHH:mm:ss[Z]')"
            :refresh-key="googleRefreshKey"
            @events="googleEvents = $event" />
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
        <TimeEntryCreateModal
            v-model:show="showSuggestionEntry"
            :initial-project-id="pickedSuggestion?.projectId ?? null"
            :initial-task-id="pickedSuggestion?.taskId ?? null"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :tags="tags"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :currency="getOrganizationCurrencyString()"
            :can-create-project="canCreateProjects()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :create-time-entry="createSuggestedTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag" />
        <div class="flex min-h-0 flex-1">
            <div class="flex min-h-0 min-w-0 flex-1 flex-col">
                <TimeEntryCalendar
                    :time-entries="currentTimeEntries"
                    :preview-events="googleEvents"
                    :projects="projects"
                    :tasks="tasks"
                    :clients="clients"
                    :tags="tags"
                    :loading="timeEntriesLoading"
                    :enable-estimated-time="isAllowedToPerformPremiumAction()"
                    :currency="getOrganizationCurrencyString()"
                    :can-create-project="canCreateProjects()"
                    :initial-date="initialDate"
                    :organization-billable-rate="organization?.billable_rate ?? null"
                    :create-time-entry="createTimeEntry"
                    :update-time-entry="updateTimeEntry"
                    :delete-time-entry="deleteTimeEntry"
                    :create-client="createClient"
                    :create-project="createProject"
                    :create-tag="createTag"
                    :activity-periods="testActivityPeriods"
                    :locked-days="lockedDays"
                    @preview-select="
                        (preview) => {
                            const event = googleEvents.find((event) => event.key === preview.key);
                            if (event) selectGoogleEvent(event);
                        }
                    "
                    @dates-change="onDatesChange"
                    @refresh="onRefresh" />
            </div>
            <template v-if="canUseTimeSuggestions()">
                <div
                    v-if="showSuggestions"
                    class="hidden w-72 shrink-0 flex-col border-l border-default-background-separator lg:flex">
                    <div
                        class="flex items-center justify-between border-b border-default-background-separator px-3 py-2">
                        <span class="text-sm font-medium">Suggestions</span>
                        <button
                            type="button"
                            class="rounded p-1 text-text-secondary hover:text-text-primary"
                            aria-label="Hide suggestions"
                            @click="showSuggestions = false">
                            <PanelRightClose class="h-4 w-4" aria-hidden="true" />
                        </button>
                    </div>
                    <TimeSuggestionsPanel
                        class="min-h-0 flex-1"
                        :lists="suggestionLists"
                        :loading="suggestionsLoading"
                        :pin-busy="pinBusy"
                        :calendar-events="googleEvents"
                        :calendar-matches="googleEventMatches"
                        :projects="projects"
                        :tasks="tasks"
                        :format-duration="formatSuggestionDuration"
                        @pick="pickSuggestion"
                        @pick-event="selectGoogleEvent"
                        @pin="pin"
                        @unpin="unpin" />
                </div>
                <button
                    v-else
                    type="button"
                    class="hidden shrink-0 items-start border-l border-default-background-separator px-1 py-2 text-text-secondary hover:text-text-primary lg:flex"
                    aria-label="Show suggestions"
                    @click="showSuggestions = true">
                    <PanelRightOpen class="h-4 w-4" aria-hidden="true" />
                </button>
            </template>
        </div>
    </AppLayout>
</template>
