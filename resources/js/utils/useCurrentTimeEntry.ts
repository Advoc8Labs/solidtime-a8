import { defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { api } from '@/packages/api/src';
import type { TimeEntry } from '@/packages/api/src';
import dayjs, { Dayjs } from 'dayjs';
import utc from 'dayjs/plugin/utc';
import {
    getCurrentMembershipId,
    getCurrentOrganizationId,
    getCurrentUserId,
} from '@/utils/useUser';
import { useLocalStorage } from '@vueuse/core';
import { useNotificationsStore } from '@/utils/notification';
import { useQueryClient } from '@tanstack/vue-query';
import axios from 'axios';

dayjs.extend(utc);

const emptyTimeEntry = {
    id: '',
    description: '',
    user_id: '',
    start: '',
    end: null,
    duration: null,
    task_id: null,
    project_id: null,
    tags: [],
    billable: false,
    type: 'work',
    organization_id: '',
} as TimeEntry;

export type ResumeTimeEntryContext = {
    description: string | null;
    project_id: string | null;
    task_id: string | null;
    tags: string[];
    billable: boolean;
};

/**
 * Time entries are loaded newest-first. Ignore scheduled entries so resuming after a break
 * always uses the latest work entry that has actually started.
 */
export function getLastWorkTimeEntry(
    timeEntries: TimeEntry[],
    currentTime: Dayjs = dayjs().utc()
): TimeEntry | null {
    return (
        timeEntries.find(
            (entry) => entry.type === 'work' && !dayjs(entry.start).utc().isAfter(currentTime)
        ) ?? null
    );
}

/** A8: the server refuses a second running timer with this key (e.g. one started in another tab or device). */
export function isTimeEntryStillRunningError(error: unknown): boolean {
    return (
        axios.isAxiosError(error) &&
        (error.response?.data as { key?: string } | undefined)?.key === 'time_entry_still_running'
    );
}

/**
 * A8: what was typed into the tracker before Start fills the blank fields of a timer that already runs
 * on the server, so it isn't lost. Fields the running timer already has are kept. Breaks take nothing.
 */
export function mergeDraftIntoRunningEntry(
    running: TimeEntry,
    draft: Pick<TimeEntry, 'description' | 'project_id' | 'task_id' | 'billable' | 'tags' | 'type'>
): { entry: TimeEntry; changed: boolean } {
    if (running.type !== 'work' || draft.type === 'break') {
        return { entry: running, changed: false };
    }
    const entry = { ...running };
    let changed = false;
    const draftDescription = draft.description?.trim() ?? '';
    if ((entry.description ?? '').trim() === '' && draftDescription !== '') {
        entry.description = draft.description;
        changed = true;
    }
    if (entry.project_id === null && draft.project_id !== null) {
        entry.project_id = draft.project_id;
        entry.task_id = draft.task_id;
        entry.billable = draft.billable;
        changed = true;
    }
    if (entry.tags.length === 0 && draft.tags.length > 0) {
        entry.tags = [...draft.tags];
        changed = true;
    }
    return { entry, changed };
}

export const useCurrentTimeEntryStore = defineStore('currentTimeEntry', () => {
    const currentTimeEntry = ref<TimeEntry>({ ...emptyTimeEntry });
    const { handleApiRequestNotifications, addNotification } = useNotificationsStore();
    const queryClient = useQueryClient();
    useLocalStorage('solidtime/current-time-entry', currentTimeEntry, {
        deep: true,
    });

    function $reset() {
        currentTimeEntry.value = { ...emptyTimeEntry };
    }

    const now = ref<null | Dayjs>(null);
    const interval = ref<ReturnType<typeof setInterval> | null>(null);

    function startLiveTimer() {
        stopLiveTimer();
        now.value = dayjs().utc();
        interval.value = setInterval(() => {
            now.value = dayjs().utc();
        }, 1000);
    }

    function stopLiveTimer() {
        if (interval.value !== null) {
            clearInterval(interval.value);
        }
    }

    /**
     * Load the server's running timer into the tracker. With `onlyIfChanged` (background sync), a timer
     * that is already loaded is left alone, so an edit in progress isn't overwritten.
     */
    async function fetchCurrentTimeEntry(options: { onlyIfChanged?: boolean } = {}) {
        const organizationId = getCurrentOrganizationId();
        if (organizationId) {
            try {
                const timeEntriesResponse = await api.getMyActiveTimeEntry({});
                if (timeEntriesResponse?.data) {
                    if (
                        options.onlyIfChanged &&
                        timeEntriesResponse.data.id === currentTimeEntry.value.id
                    ) {
                        return;
                    }
                    if (currentTimeEntry.value.id === '') {
                        // A8: a timer started elsewhere while something was typed here: keep the typing
                        await adoptRunningTimeEntry(
                            timeEntriesResponse.data,
                            currentTimeEntry.value
                        );
                    } else {
                        currentTimeEntry.value = timeEntriesResponse.data;
                    }
                } else if (currentTimeEntry.value.id !== '') {
                    // No active time entry on server
                    // Only reset if we had a previously started timer (has an ID)
                    // Don't reset if user is preparing a new time entry (no ID yet)
                    currentTimeEntry.value = { ...emptyTimeEntry };
                }
            } catch {
                // API error (e.g., 404 when no active time entry)
                // Only reset if we had a previously started timer (has an ID)
                // Don't reset if user is preparing a new time entry (no ID yet)
                if (currentTimeEntry.value.id !== '') {
                    currentTimeEntry.value = { ...emptyTimeEntry };
                }
            }
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    /** A8: `silent` leaves the "Timer started!" toast to the caller, which says more (e.g. what was stopped). */
    async function startTimer(silent = false) {
        const organization = getCurrentOrganizationId();
        const membership = getCurrentMembershipId();
        if (organization && membership) {
            const startTime =
                currentTimeEntry.value.start !== ''
                    ? currentTimeEntry.value.start
                    : dayjs().utc().format();
            const draft = { ...currentTimeEntry.value, tags: [...currentTimeEntry.value.tags] };
            // A8: a timer that already runs on the server (another tab or device) is loaded, not an error
            let alreadyRunning = false;
            const response = await handleApiRequestNotifications(async () => {
                try {
                    return await api.createTimeEntry(
                        {
                            member_id: membership,
                            start: startTime,
                            description: draft.description,
                            project_id: draft.project_id,
                            task_id: draft.task_id,
                            billable: draft.billable,
                            type: draft.type ?? 'work',
                            tags: draft.tags,
                        },
                        { params: { organization: organization } }
                    );
                } catch (error) {
                    if (isTimeEntryStillRunningError(error)) {
                        alreadyRunning = true;
                        return null;
                    }
                    throw error;
                }
            });
            if (alreadyRunning) {
                await loadRunningTimerAfterRefusedStart(draft);
                return;
            }
            if (response?.data) {
                if (!silent) {
                    addNotification('success', 'Timer started!');
                }
                currentTimeEntry.value = response.data;
            }
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    /** Load a running server timer, filling its blank fields with what was typed here (saved if anything changed). */
    async function adoptRunningTimeEntry(running: TimeEntry, draft: TimeEntry): Promise<boolean> {
        // A timer in another organization is only shown (the tracker offers to switch), never merged:
        // the typed project and tags belong to this organization
        if (running.organization_id !== getCurrentOrganizationId()) {
            currentTimeEntry.value = running;
            return false;
        }
        const { entry, changed } = mergeDraftIntoRunningEntry(running, draft);
        currentTimeEntry.value = entry;
        if (changed) {
            await updateTimer();
        }
        return changed;
    }

    async function loadRunningTimerAfterRefusedStart(draft: TimeEntry) {
        let running: TimeEntry | null = null;
        try {
            running = (await api.getMyActiveTimeEntry({}))?.data ?? null;
        } catch {
            running = null;
        }
        if (running === null) {
            // Stopped elsewhere in the meantime: nothing runs now, keep what was typed
            addNotification(
                'error',
                'The timer could not be started',
                'Another timer was running. Please try again.'
            );
            return;
        }
        const changed = await adoptRunningTimeEntry(running, draft);
        addNotification(
            'success',
            'Your timer was already running',
            changed
                ? 'It was started in another tab or device. It is shown here now, with what you typed added.'
                : 'It was started in another tab or device. It is shown here now.'
        );
    }

    async function stopTimer(endTime?: string, silent = false) {
        const user = getCurrentUserId();
        const organization = getCurrentOrganizationId();
        if (organization) {
            const currentDateTime = endTime ?? dayjs().utc().format();
            await handleApiRequestNotifications(
                () =>
                    api.updateTimeEntry(
                        {
                            user_id: user,
                            start: currentTimeEntry.value.start,
                            end: currentDateTime,
                        },
                        {
                            params: {
                                organization: organization,
                                timeEntry: currentTimeEntry.value.id,
                            },
                        }
                    ),
                silent ? undefined : 'Timer stopped!'
            );
            $reset();
        } else {
            throw new Error('Failed to stop current timer because organization ID is missing.');
        }
    }

    async function startBreak() {
        const organization = getCurrentOrganizationId();
        const membership = getCurrentMembershipId();
        if (!organization || !membership) {
            throw new Error('Failed to start break because organization ID is missing.');
        }
        // One timestamp for both the work end and the break start, so the entries touch exactly
        const switchTime = dayjs().utc().format();
        if (isActive.value && currentTimeEntry.value.type !== 'break') {
            await stopTimer(switchTime);
        }
        startLiveTimer();
        const response = await handleApiRequestNotifications(
            () =>
                api.createTimeEntry(
                    {
                        member_id: membership,
                        start: switchTime,
                        billable: false,
                        type: 'break',
                    },
                    { params: { organization: organization } }
                ),
            'Break started!',
            'Your timer was stopped, but the break could not be started.'
        );
        if (response?.data) {
            currentTimeEntry.value = response.data;
        } else {
            stopLiveTimer();
        }
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    }

    async function resumeWorkAfterBreak(context: ResumeTimeEntryContext) {
        if (isActive.value && currentTimeEntry.value.type === 'break') {
            stopLiveTimer();
            await stopTimer();
        }
        currentTimeEntry.value = {
            ...emptyTimeEntry,
            description: context.description ?? '',
            project_id: context.project_id,
            task_id: context.task_id,
            tags: context.tags ?? [],
            billable: context.billable,
        };
        startLiveTimer();
        await startTimer();
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    }

    async function updateTimer() {
        const user = getCurrentUserId();
        const organization = getCurrentOrganizationId();
        if (organization) {
            const response = await handleApiRequestNotifications(
                () =>
                    api.updateTimeEntry(
                        {
                            description: currentTimeEntry.value.description,
                            user_id: user,
                            project_id: currentTimeEntry.value.project_id,
                            task_id: currentTimeEntry.value.task_id,
                            start: currentTimeEntry.value.start,
                            billable: currentTimeEntry.value.billable,
                            end: currentTimeEntry.value.end,
                            tags: currentTimeEntry.value.tags,
                        },
                        {
                            params: {
                                organization: organization,
                                timeEntry: currentTimeEntry.value.id,
                            },
                        }
                    ),
                'Time entry updated!'
            );
            if (response?.data) {
                if (response.data.end === null) {
                    currentTimeEntry.value = response.data;
                } else {
                    $reset();
                    stopLiveTimer();
                }
            }
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    const isActive = computed(() => {
        if (currentTimeEntry.value) {
            return (
                currentTimeEntry.value.start !== '' &&
                currentTimeEntry.value.start !== null &&
                currentTimeEntry.value.end === null
            );
        }
        return false;
    });

    const isOnBreak = computed(() => {
        return isActive.value && currentTimeEntry.value.type === 'break';
    });

    watch(
        isActive,
        (active) => {
            if (active) {
                startLiveTimer();
            } else {
                stopLiveTimer();
            }
        },
        { immediate: true }
    );

    async function setActiveState(newState: boolean, options: { silent?: boolean } = {}) {
        if (newState) {
            startLiveTimer();
            await startTimer(options.silent ?? false);
        } else {
            stopLiveTimer();
            await stopTimer(undefined, options.silent ?? false);
        }
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    }

    return {
        currentTimeEntry,
        fetchCurrentTimeEntry,
        updateTimer,
        isActive,
        isOnBreak,
        startBreak,
        resumeWorkAfterBreak,
        startLiveTimer,
        stopLiveTimer,
        now,
        setActiveState,
        $reset,
    };
});
