import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive, toRefs } from 'vue';
import type { TimeEntry } from '@/packages/api/src';

const state = reactive({
    currentTimeEntry: {
        id: '',
        start: '',
        end: null as string | null,
        description: '' as string | null,
        project_id: null as string | null,
        task_id: null as string | null,
        tags: [] as string[],
        billable: false,
        type: 'work' as 'work' | 'break',
    },
    isActive: false,
});
const setActiveState = vi.fn();
const addNotification = vi.fn();
const handleApiRequestNotifications = vi.fn((request: () => Promise<unknown>) => request());
const invalidateQueries = vi.fn();
const deleteTimeEntry = vi.fn();
const deleteTimeEntries = vi.fn();
const createTimeEntry = vi.fn();

vi.mock('pinia', () => ({ storeToRefs: () => toRefs(state) }));
vi.mock('@tanstack/vue-query', () => ({ useQueryClient: () => ({ invalidateQueries }) }));
vi.mock('@/packages/api/src', () => ({
    api: {
        deleteTimeEntry: (...args: unknown[]) => deleteTimeEntry(...args),
        deleteTimeEntries: (...args: unknown[]) => deleteTimeEntries(...args),
        createTimeEntry: (...args: unknown[]) => createTimeEntry(...args),
    },
}));
vi.mock('@/utils/useCurrentTimeEntry', () => ({
    useCurrentTimeEntryStore: () => ({ setActiveState }),
}));
vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ addNotification, handleApiRequestNotifications }),
}));
vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: () => 'organization-1',
    getCurrentMembershipId: () => 'member-1',
}));

const { useTimeEntryActions } = await import('./useTimeEntryActions');

function entry(overrides: Partial<TimeEntry> = {}): TimeEntry {
    return {
        id: 'entry-1',
        start: '2026-12-14T09:00:00Z',
        end: '2026-12-14T10:00:00Z',
        duration: 3600,
        description: 'Design review',
        project_id: 'project-1',
        task_id: null,
        organization_id: 'organization-1',
        user_id: 'user-1',
        tags: [],
        billable: true,
        type: 'work',
        ...overrides,
    } as TimeEntry;
}

beforeEach(() => {
    vi.clearAllMocks();
    state.isActive = false;
    state.currentTimeEntry.id = '';
    state.currentTimeEntry.start = '';
    state.currentTimeEntry.description = '';
});

describe('startTimerFrom', () => {
    it('starts a timer with the details of the entry when nothing runs', async () => {
        await useTimeEntryActions().startTimerFrom(entry());

        expect(setActiveState).toHaveBeenCalledOnce();
        expect(setActiveState).toHaveBeenCalledWith(true, { silent: false });
        expect(state.currentTimeEntry.description).toBe('Design review');
        expect(state.currentTimeEntry.project_id).toBe('project-1');
        expect(addNotification).not.toHaveBeenCalled();
    });

    it('stops the running timer first and says so in one notification', async () => {
        state.isActive = true;
        state.currentTimeEntry.id = 'running-1';
        state.currentTimeEntry.description = 'Client call';
        state.currentTimeEntry.start = new Date(Date.now() - 65 * 60 * 1000).toISOString();

        await useTimeEntryActions().startTimerFrom(entry());

        expect(setActiveState.mock.calls).toEqual([
            [false, { silent: true }],
            [true, { silent: true }],
        ]);
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            "Stopped 'Client call' (1h 05m) and started 'Design review'"
        );
    });
});

describe('duplicateTimeEntry', () => {
    it('creates a copy without touching the running timer', async () => {
        state.isActive = true;
        state.currentTimeEntry.id = 'running-1';
        createTimeEntry.mockResolvedValue({ data: entry({ id: 'copy' }) });

        await useTimeEntryActions().duplicateTimeEntry(entry());

        expect(createTimeEntry).toHaveBeenCalledWith(
            expect.objectContaining({
                start: '2026-12-14T09:00:00Z',
                end: '2026-12-14T10:00:00Z',
                member_id: 'member-1',
            }),
            { params: { organization: 'organization-1' } }
        );
        expect(setActiveState).not.toHaveBeenCalled();
    });
});

describe('deleteTimeEntries', () => {
    it('deletes one entry with an Undo that recreates it', async () => {
        deleteTimeEntry.mockResolvedValue(undefined);
        createTimeEntry.mockResolvedValue({ data: entry({ id: 'restored' }) });

        await useTimeEntryActions().deleteTimeEntries([entry()]);

        expect(deleteTimeEntry).toHaveBeenCalledWith(undefined, {
            params: { organization: 'organization-1', timeEntry: 'entry-1' },
        });
        const [type, title, , action] = addNotification.mock.calls[0]!;
        expect(type).toBe('success');
        expect(title).toBe('Deleted 1 time entry');
        expect(action.label).toBe('Undo');

        await action.onClick();
        expect(createTimeEntry).toHaveBeenCalledWith(
            expect.objectContaining({ start: '2026-12-14T09:00:00Z', project_id: 'project-1' }),
            { params: { organization: 'organization-1' } }
        );
    });

    it('deletes several entries at once without Undo and reports the locked ones', async () => {
        deleteTimeEntries.mockResolvedValue({ success: ['entry-1'], error: ['entry-2'] });

        await useTimeEntryActions().deleteTimeEntries([entry(), entry({ id: 'entry-2' })]);

        expect(deleteTimeEntries).toHaveBeenCalledWith(undefined, {
            queries: { ids: ['entry-1', 'entry-2'] },
            params: { organization: 'organization-1' },
        });
        expect(addNotification).toHaveBeenCalledWith(
            'error',
            "Couldn't delete 1 time entry",
            'Entries on submitted or approved timesheet days are locked.'
        );
        // The one entry that was deleted came from a bulk delete the user confirmed: no Undo
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Deleted 1 time entry',
            undefined,
            undefined
        );
    });

    it('offers no Undo for the running timer', async () => {
        deleteTimeEntry.mockResolvedValue(undefined);

        await useTimeEntryActions().deleteTimeEntries([entry({ end: null })]);

        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Deleted 1 time entry',
            undefined,
            undefined
        );
    });
});
