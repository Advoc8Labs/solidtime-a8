import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import type { TimeEntry } from '@/packages/api/src';
import { api } from '@/packages/api/src';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { TimesheetRow } from '@/utils/useTimesheetGrid';
import { NOTHING_TO_COPY, useCopyLastWeek } from './useCopyLastWeek';

const addNotification = vi.fn();
const fetchTimesheetEntries = vi.fn();

vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: vi.fn(() => 'org-1'),
    getCurrentMembershipId: vi.fn(() => 'mem-1'),
}));

vi.mock('@tanstack/vue-query', () => ({
    useQueryClient: () => ({ invalidateQueries: vi.fn() }),
}));

vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ addNotification }),
}));

vi.mock('@/utils/useTimesheetQuery', () => ({
    fetchTimesheetEntries: (...args: unknown[]) => fetchTimesheetEntries(...args),
}));

let nextId = 0;
vi.mock('@/packages/api/src', () => ({
    api: {
        createTimeEntry: vi.fn(async () => ({ data: { id: `created-${++nextId}` } })),
        deleteTimeEntries: vi.fn(async () => undefined),
    },
}));

const dayjs = getDayJsInstance();
// A Monday, in UTC (test-setup sets the user timezone to UTC)
const WEEK_START = '2026-04-13';
const weekDays = Array.from({ length: 7 }, (_, i) =>
    dayjs.utc(WEEK_START).add(i, 'day').format('YYYY-MM-DD')
);

function lastWeekEntry(date: string, hours: number, projectId = 'p-1'): TimeEntry {
    const start = `${date}T10:00:00Z`;
    return {
        id: `prev-${date}-${projectId}`,
        start,
        end: dayjs.utc(start).add(hours, 'hour').format(),
        duration: hours * 3600,
        description: null,
        member_id: 'mem-1',
        project_id: projectId,
        task_id: null,
        billable: false,
        tags: [],
        type: 'work',
    } as unknown as TimeEntry;
}

function setup() {
    let slotId = 0;
    const addSlot = vi.fn(() => `slot-${++slotId}`);
    const removeSlot = vi.fn();
    const copy = useCopyLastWeek(
        ref(dayjs.utc(WEEK_START)),
        ref(weekDays),
        ref<TimesheetRow[]>([]),
        ref<TimeEntry[]>([]),
        addSlot,
        ref(false),
        removeSlot
    );
    return { ...copy, addSlot, removeSlot };
}

describe('useCopyLastWeek', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        nextId = 0;
    });

    it('says there is nothing to copy when last week is empty', async () => {
        fetchTimesheetEntries.mockResolvedValue({ data: [] });
        const { copyLastWeekWithTime, copyLastWeekRows } = setup();

        await copyLastWeekWithTime();
        await copyLastWeekRows();

        expect(api.createTimeEntry).not.toHaveBeenCalled();
        expect(addNotification).toHaveBeenNthCalledWith(1, 'success', NOTHING_TO_COPY);
        expect(addNotification).toHaveBeenNthCalledWith(2, 'success', NOTHING_TO_COPY);
    });

    it('reports the count with an Undo that deletes the created entries and added rows', async () => {
        fetchTimesheetEntries.mockResolvedValue({
            data: [lastWeekEntry('2026-04-06', 2), lastWeekEntry('2026-04-08', 3, 'p-2')],
        });
        const { copyLastWeekWithTime, removeSlot } = setup();

        await copyLastWeekWithTime();

        expect(api.createTimeEntry).toHaveBeenCalledTimes(2);
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Copied 2 entries from last week',
            undefined,
            expect.objectContaining({ label: 'Undo' })
        );

        const action = addNotification.mock.calls[0]![3] as { onClick: () => void };
        action.onClick();
        await vi.waitFor(() => expect(removeSlot).toHaveBeenCalledTimes(2));

        expect(api.deleteTimeEntries).toHaveBeenCalledWith(undefined, {
            queries: { ids: ['created-1', 'created-2'] },
            params: { organization: 'org-1' },
        });
        expect(removeSlot).toHaveBeenCalledWith('slot-1');
        expect(removeSlot).toHaveBeenCalledWith('slot-2');
        expect(addNotification).toHaveBeenLastCalledWith('success', 'Removed 2 copied entries');
    });

    it('keeps the rows and says so when the undo fails', async () => {
        fetchTimesheetEntries.mockResolvedValue({ data: [lastWeekEntry('2026-04-06', 1)] });
        vi.mocked(api.deleteTimeEntries).mockRejectedValueOnce(new Error('boom'));
        const { copyLastWeekWithTime, undoCopy, removeSlot } = setup();

        await copyLastWeekWithTime();
        await undoCopy(['created-1'], ['slot-1']);

        expect(removeSlot).not.toHaveBeenCalled();
        expect(addNotification).toHaveBeenLastCalledWith(
            'error',
            'Could not undo the copy',
            expect.any(String)
        );
    });

    it('places a copy at the same time of day on the same weekday', async () => {
        fetchTimesheetEntries.mockResolvedValue({ data: [lastWeekEntry('2026-04-07', 2)] });
        const { copyLastWeekWithTime } = setup();

        await copyLastWeekWithTime();

        expect(api.createTimeEntry).toHaveBeenCalledWith(
            expect.objectContaining({
                start: '2026-04-14T10:00:00Z',
                end: '2026-04-14T12:00:00Z',
            }),
            { params: { organization: 'org-1' } }
        );
    });
});
