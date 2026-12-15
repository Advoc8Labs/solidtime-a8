/**
 * A8: the actions of the Time page, Calendar and Dashboard on time entries that touch the running timer
 * or can't be taken back otherwise: start a timer from an entry (stopping the running one says so),
 * stop, duplicate without touching the timer, delete with Undo, and discard the running timer.
 */
import { storeToRefs } from 'pinia';
import { useQueryClient } from '@tanstack/vue-query';
import { api, type TimeEntry } from '@/packages/api/src';
import { useCurrentTimeEntryStore } from '@/utils/useCurrentTimeEntry';
import { useNotificationsStore } from '@/utils/notification';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import {
    restoreBodyFrom,
    timeEntriesCount,
    timerSwitchMessage,
} from '@/packages/ui/src/TimeEntry/timeEntryActions';

type EntryDetails = Pick<
    TimeEntry,
    'description' | 'project_id' | 'task_id' | 'billable' | 'tags' | 'type'
>;

function deleteErrorIds(response: unknown): string[] {
    const error = (response as { error?: unknown } | undefined)?.error;
    return Array.isArray(error) ? error.filter((id): id is string => typeof id === 'string') : [];
}

export function useTimeEntryActions() {
    const store = useCurrentTimeEntryStore();
    const { currentTimeEntry, isActive } = storeToRefs(store);
    const { addNotification, handleApiRequestNotifications } = useNotificationsStore();
    const queryClient = useQueryClient();

    function refresh() {
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    }

    /**
     * Start a new timer with the details of an entry. A running timer is stopped first, and one
     * notification says what was stopped and what was started.
     */
    async function startTimerFrom(entry: EntryDetails) {
        const running =
            isActive.value && currentTimeEntry.value.id !== ''
                ? { ...currentTimeEntry.value }
                : null;
        if (running) {
            await store.setActiveState(false, { silent: true });
        }
        currentTimeEntry.value = {
            ...currentTimeEntry.value,
            start: '',
            end: null,
            description: entry.description,
            project_id: entry.type === 'break' ? null : entry.project_id,
            task_id: entry.type === 'break' ? null : entry.task_id,
            tags: entry.type === 'break' ? [] : [...entry.tags],
            billable: entry.type === 'break' ? false : entry.billable,
            type: entry.type,
        };
        await store.setActiveState(true, { silent: running !== null });
        if (running) {
            const dayjs = getDayJsInstance();
            const seconds = dayjs().diff(dayjs(running.start), 'second');
            addNotification('success', timerSwitchMessage(running, seconds, entry));
        }
    }

    async function stopTimer() {
        await store.setActiveState(false);
    }

    /** A copy with the same times and details. The running timer is left alone. */
    async function duplicateTimeEntry(entry: TimeEntry) {
        const organization = getCurrentOrganizationId();
        const memberId = getCurrentMembershipId();
        if (!organization || !memberId) {
            return;
        }
        await handleApiRequestNotifications(
            () =>
                api.createTimeEntry(
                    { ...restoreBodyFrom(entry), member_id: memberId },
                    { params: { organization } }
                ),
            'Time entry duplicated',
            'Failed to duplicate time entry'
        );
        refresh();
    }

    async function restoreTimeEntries(entries: TimeEntry[]) {
        const organization = getCurrentOrganizationId();
        const memberId = getCurrentMembershipId();
        if (!organization || !memberId) {
            return;
        }
        try {
            for (const entry of entries) {
                await handleApiRequestNotifications(
                    () =>
                        api.createTimeEntry(
                            { ...restoreBodyFrom(entry), member_id: memberId },
                            { params: { organization } }
                        ),
                    undefined,
                    'Failed to restore the time entry'
                );
            }
            addNotification('success', `Restored ${timeEntriesCount(entries.length)}`);
        } finally {
            refresh();
        }
    }

    /**
     * Delete entries. Finished entries the user deleted one by one can be restored with Undo: the
     * notification recreates them with the same times and details. Several entries are confirmed
     * by the caller before this runs, so they get no Undo.
     */
    async function deleteTimeEntries(entries: TimeEntry[]) {
        const organization = getCurrentOrganizationId();
        if (!organization || entries.length === 0) {
            return;
        }
        // One entry goes through the single endpoint, which explains a refusal (a locked day) itself
        const response =
            entries.length === 1
                ? await handleApiRequestNotifications(
                      () =>
                          api.deleteTimeEntry(undefined, {
                              params: { organization, timeEntry: entries[0]!.id },
                          }),
                      undefined,
                      'Failed to delete the time entry'
                  ).finally(refresh)
                : await handleApiRequestNotifications(
                      () =>
                          api.deleteTimeEntries(undefined, {
                              queries: { ids: entries.map((entry) => entry.id) },
                              params: { organization },
                          }),
                      undefined,
                      'Failed to delete time entries'
                  ).finally(refresh);
        // The endpoint answers 200 with the ids it could not delete (other members' entries, or
        // entries on submitted or approved timesheet days)
        const failedIds = deleteErrorIds(response);
        const deleted = entries.filter((entry) => !failedIds.includes(entry.id));
        if (failedIds.length > 0) {
            addNotification(
                'error',
                `Couldn't delete ${timeEntriesCount(failedIds.length)}`,
                'Entries on submitted or approved timesheet days are locked.'
            );
        }
        if (deleted.length === 0) {
            return;
        }
        const restorable = entries.length === 1 && deleted.length === 1 && deleted[0]!.end !== null;
        addNotification(
            'success',
            `Deleted ${timeEntriesCount(deleted.length)}`,
            undefined,
            restorable ? { label: 'Undo', onClick: () => restoreTimeEntries(deleted) } : undefined
        );
    }

    /** Delete the running timer without saving its time. Callers confirm first. */
    async function discardRunningTimer() {
        const organization = getCurrentOrganizationId();
        const id = currentTimeEntry.value.id;
        if (!organization || !id) {
            return;
        }
        await handleApiRequestNotifications(
            () =>
                api.deleteTimeEntry(undefined, {
                    params: { organization, timeEntry: id },
                }),
            'Timer discarded',
            'Failed to discard the timer'
        );
        store.stopLiveTimer();
        store.$reset();
        refresh();
        await store.fetchCurrentTimeEntry();
    }

    return {
        startTimerFrom,
        stopTimer,
        duplicateTimeEntry,
        deleteTimeEntries,
        restoreTimeEntries,
        discardRunningTimer,
    };
}
