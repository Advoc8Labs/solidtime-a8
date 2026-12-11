import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref } from 'vue';
import type { PlanCell, PlanLine, ProjectPlan } from '@/packages/api/src';
import { api } from '@/packages/api/src';
import { usePlanEditor } from './useProjectPlan';
import { cellKey } from './planGrid';

const addNotification = vi.fn();
const setQueriesData = vi.fn();
const invalidateQueries = vi.fn(async () => undefined);

vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: vi.fn(() => 'org-1'),
}));

vi.mock('@tanstack/vue-query', () => ({
    useQueryClient: () => ({ setQueriesData, invalidateQueries }),
}));

vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({
        addNotification,
        handleApiRequestNotifications: async <T>(request: () => Promise<T>) => request(),
    }),
}));

vi.mock('@/packages/api/src', () => ({
    api: {
        upsertPlanCells: vi.fn(async (body: { cells: PlanCell[] }) => ({
            data: [] as PlanLine[],
            body,
        })),
        shiftAllocation: vi.fn(),
        shiftProjectPlan: vi.fn(),
        stretchAllocation: vi.fn(),
    },
}));

const H = 3600;
const upsert = vi.mocked(api.upsertPlanCells);
const shiftAllocation = vi.mocked(api.shiftAllocation);
const shiftProjectPlan = vi.mocked(api.shiftProjectPlan);
const stretchAllocation = vi.mocked(api.stretchAllocation);

function line(weeks: Record<string, number>): PlanLine {
    const entries = Object.entries(weeks).map(([week_start, seconds]) => ({ week_start, seconds }));
    return {
        id: 'a',
        project_id: 'project',
        member_id: 'member-a',
        member_name: 'Maya',
        member_is_placeholder: false,
        member_job_title: null,
        role_label: null,
        is_tentative: false,
        counts_as_tentative: false,
        note: null,
        sort_order: 0,
        total_seconds: entries.reduce((sum, week) => sum + week.seconds, 0),
        weeks: entries,
        created_at: null,
        updated_at: null,
    };
}

function setup(weeks: Record<string, number>) {
    const plan = ref({ lines: [line(weeks)] } as unknown as ProjectPlan);
    const scope = effectScope();
    const editor = scope.run(() => usePlanEditor('project', plan))!;
    return { editor, plan, scope };
}

beforeEach(() => {
    vi.useFakeTimers();
    upsert.mockClear();
    shiftAllocation.mockReset();
    shiftProjectPlan.mockReset();
    stretchAllocation.mockReset();
    addNotification.mockClear();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('usePlanEditor', () => {
    it('batches edits within the debounce into one deduplicated call', async () => {
        const { editor } = setup({ '2026-12-07': 8 * H });
        editor.editCells([{ allocation_id: 'a', week_start: '2026-12-07', seconds: 4 * H }]);
        editor.editCells([{ allocation_id: 'a', week_start: '2026-12-14', seconds: 2 * H }]);
        editor.editCells([{ allocation_id: 'a', week_start: '2026-12-07', seconds: 6 * H }]);

        expect(editor.pending.value.get(cellKey('a', '2026-12-07'))).toBe(6 * H);
        expect(upsert).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(400);

        expect(upsert).toHaveBeenCalledTimes(1);
        expect(upsert.mock.calls[0]![0]).toEqual({
            cells: [
                { allocation_id: 'a', week_start: '2026-12-14', seconds: 2 * H },
                { allocation_id: 'a', week_start: '2026-12-07', seconds: 6 * H },
            ],
        });
        expect(editor.pending.value.size).toBe(0);
    });

    it('undoes an edit by sending the previous values', async () => {
        const { editor } = setup({ '2026-12-07': 8 * H });
        editor.editCells([{ allocation_id: 'a', week_start: '2026-12-07', seconds: 3 * H }], {
            label: 'Changed',
            toast: true,
        });
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Changed',
            undefined,
            expect.objectContaining({ label: 'Undo' })
        );
        expect(editor.undoCount.value).toBe(1);

        await vi.advanceTimersByTimeAsync(400);
        const undone = editor.undo();
        await vi.advanceTimersByTimeAsync(400);
        await undone;

        expect(upsert).toHaveBeenCalledTimes(2);
        expect(upsert.mock.calls[1]![0]).toEqual({
            cells: [{ allocation_id: 'a', week_start: '2026-12-07', seconds: 8 * H }],
        });
        expect(editor.undoCount.value).toBe(0);
    });

    it('drops the optimistic value when saving fails', async () => {
        const { editor } = setup({ '2026-12-07': 8 * H });
        upsert.mockRejectedValueOnce(new Error('nope'));
        editor.editCells([{ allocation_id: 'a', week_start: '2026-12-07', seconds: 1 * H }]);
        await vi.advanceTimersByTimeAsync(400);
        expect(editor.pending.value.size).toBe(0);
    });

    it('makes a row action undoable through the cells endpoint', async () => {
        const { editor, plan } = setup({ '2026-12-07': 8 * H });
        shiftAllocation.mockResolvedValueOnce({ data: line({ '2026-12-14': 8 * H }) });
        await editor.shift(plan.value.lines[0]!, 1);

        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Moved Maya 1 week later',
            undefined,
            expect.objectContaining({ label: 'Undo' })
        );
        const undone = editor.undo();
        await vi.advanceTimersByTimeAsync(400);
        await undone;
        expect(upsert.mock.calls[0]![0]).toEqual({
            cells: [
                { allocation_id: 'a', week_start: '2026-12-07', seconds: 8 * H },
                { allocation_id: 'a', week_start: '2026-12-14', seconds: 0 },
            ],
        });
    });

    it('shifts everyone and undoes by shifting back', async () => {
        const { editor } = setup({ '2026-12-07': 8 * H });
        const project = { starts_on: '2026-12-21' };
        shiftProjectPlan.mockResolvedValue({
            data: [line({ '2026-12-21': 8 * H })],
            project,
        } as never);
        await editor.shiftAll(2);
        expect(shiftProjectPlan.mock.calls[0]![0]).toEqual({ weeks: 2 });
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Moved everyone 2 weeks later',
            undefined,
            expect.objectContaining({ label: 'Undo' })
        );
        await editor.undo();
        expect(shiftProjectPlan.mock.calls[1]![0]).toEqual({ weeks: -2 });
        expect(editor.undoCount.value).toBe(0);
    });

    it('fits lines into new dates as one undoable change', async () => {
        const { editor, plan } = setup({ '2026-12-07': 8 * H });
        stretchAllocation.mockResolvedValueOnce({
            data: line({ '2026-12-07': 4 * H, '2026-12-14': 4 * H }),
        } as never);
        await editor.fitAll(plan.value.lines, '2026-12-07', '2026-12-20');
        expect(stretchAllocation.mock.calls[0]![0]).toEqual({
            starts_on: '2026-12-07',
            ends_on: '2026-12-20',
        });
        expect(editor.undoCount.value).toBe(1);
        const undone = editor.undo();
        await vi.advanceTimersByTimeAsync(400);
        await undone;
        expect(upsert.mock.calls.at(-1)![0]).toEqual({
            cells: [
                { allocation_id: 'a', week_start: '2026-12-07', seconds: 8 * H },
                { allocation_id: 'a', week_start: '2026-12-14', seconds: 0 },
            ],
        });
    });
});
