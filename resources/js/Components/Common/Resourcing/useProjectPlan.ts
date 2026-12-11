import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, onScopeDispose, ref, shallowRef, toValue, type MaybeRefOrGetter } from 'vue';
import { api } from '@/packages/api/src';
import type {
    CreateAllocationBody,
    PlanCell,
    PlanLine,
    ProjectPlan,
    SplitAllocationBody,
    StretchAllocationBody,
    UpdateAllocationBody,
    UpdateProjectPlanBody,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import {
    UndoStack,
    cellKey,
    dedupeCells,
    mergeLines,
    previousCells,
    removeLine,
    restoreLineCells,
} from './planGrid';

const CELL_DEBOUNCE_MS = 400;

function requireOrganizationId(): string {
    const organizationId = getCurrentOrganizationId();
    if (!organizationId) {
        throw new Error('No organization');
    }
    return organizationId;
}

export function projectPlanKeyPrefix(projectId: string) {
    return ['project-plan', getCurrentOrganizationId(), projectId] as const;
}

/**
 * The plan of a project. Lines come with all their weeks; capacity, load and actuals only for `from`–`to`
 * (or the server default when the range is null), so the query refetches when the user pages.
 */
export function useProjectPlanQuery(
    projectId: MaybeRefOrGetter<string>,
    range: MaybeRefOrGetter<{ from: string; to: string } | null>,
    enabled: MaybeRefOrGetter<boolean> = true
) {
    const query = useQuery({
        queryKey: computed(() => [
            ...projectPlanKeyPrefix(toValue(projectId)),
            toValue(range)?.from ?? null,
            toValue(range)?.to ?? null,
        ]),
        queryFn: async () => {
            const r = toValue(range);
            const response = await api.getProjectPlan({
                params: { organization: requireOrganizationId(), project: toValue(projectId) },
                queries: r ? { from: r.from, to: r.to } : {},
            });
            return response.data;
        },
        enabled: () => !!getCurrentOrganizationId() && toValue(enabled),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 15,
    });

    const plan = computed<ProjectPlan | null>(() => query.data.value ?? null);

    return { ...query, plan };
}

export interface PlanUndoEntry {
    label: string;
    undo: () => Promise<void> | void;
}

/**
 * Everything that changes a plan: optimistic cell edits batched to `upsertPlanCells`, the row actions, adding and
 * removing lines and the project window. Responses are merged into every cached copy of the plan (all ranges),
 * then the plan is refetched in the background so capacity and load catch up.
 */
export function usePlanEditor(
    projectId: MaybeRefOrGetter<string>,
    plan: MaybeRefOrGetter<ProjectPlan | null>
) {
    const queryClient = useQueryClient();
    const notifications = useNotificationsStore();
    const { handleApiRequestNotifications, addNotification } = notifications;

    /** Optimistic values per `allocation|week`, until the server has them. */
    const pending = shallowRef<Map<string, number>>(new Map());
    const saving = ref(false);
    const undoStack = new UndoStack<PlanUndoEntry>();
    const undoCount = ref(0);

    let queue: PlanCell[] = [];
    let timer: ReturnType<typeof setTimeout> | null = null;
    let inFlight: Promise<void> | null = null;

    function params<T extends Record<string, string>>(extra: T) {
        return { params: { organization: requireOrganizationId(), ...extra } };
    }

    function updateCache(updater: (plan: ProjectPlan) => ProjectPlan) {
        queryClient.setQueriesData<ProjectPlan>(
            { queryKey: projectPlanKeyPrefix(toValue(projectId)) },
            (old) => (old ? updater(old) : old)
        );
    }

    function refresh() {
        return queryClient.invalidateQueries({
            queryKey: projectPlanKeyPrefix(toValue(projectId)),
        });
    }

    function mergeChangedLines(lines: PlanLine[]) {
        updateCache((old) => mergeLines(old, lines));
    }

    function setPending(cells: PlanCell[]) {
        const next = new Map(pending.value);
        for (const cell of cells) {
            next.set(cellKey(cell.allocation_id, cell.week_start), cell.seconds);
        }
        pending.value = next;
    }

    function clearPending(cells: PlanCell[], onlyIfUnchanged: boolean) {
        const next = new Map(pending.value);
        for (const cell of cells) {
            const key = cellKey(cell.allocation_id, cell.week_start);
            if (!onlyIfUnchanged || next.get(key) === cell.seconds) {
                next.delete(key);
            }
        }
        pending.value = next;
    }

    function pushUndo(entry: PlanUndoEntry, toast: boolean) {
        undoStack.push(entry);
        undoCount.value = undoStack.size;
        if (toast) {
            addNotification('success', entry.label, undefined, {
                label: 'Undo',
                onClick: () => {
                    // The toast undoes its own change only while it is the latest one.
                    if (undoStack.peek() !== entry) {
                        addNotification('error', 'Undo the later changes first (Ctrl/⌘+Z)');
                        return;
                    }
                    undo().catch(() => undefined);
                },
            });
        }
    }

    async function flush(): Promise<void> {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
        while (inFlight) {
            await inFlight;
        }
        if (queue.length === 0) return;
        const cells = dedupeCells(queue);
        queue = [];
        saving.value = true;
        inFlight = (async () => {
            try {
                const response = await handleApiRequestNotifications(
                    () => api.upsertPlanCells({ cells }, params({ project: toValue(projectId) })),
                    undefined,
                    'Failed to save the plan'
                );
                mergeChangedLines(response.data);
                clearPending(cells, true);
                refresh();
            } catch {
                // Roll back the optimistic values that were not overwritten since.
                clearPending(cells, true);
            } finally {
                saving.value = false;
                inFlight = null;
            }
        })();
        await inFlight;
        if (queue.length > 0) {
            schedule();
        }
    }

    function schedule() {
        if (timer) clearTimeout(timer);
        timer = setTimeout(() => {
            void flush();
        }, CELL_DEBOUNCE_MS);
    }

    /**
     * Sets cells optimistically and queues them for saving. With a label, the change can be undone (Ctrl/Cmd+Z);
     * `toast` also shows a notification with an Undo button.
     */
    function editCells(cells: PlanCell[], options: { label?: string; toast?: boolean } = {}) {
        if (cells.length === 0) return;
        const current = toValue(plan);
        if (options.label && current) {
            const previous = previousCells(current.lines, cells, pending.value);
            pushUndo(
                {
                    label: options.label,
                    undo: () => editCells(previous),
                },
                options.toast ?? false
            );
        }
        setPending(cells);
        queue.push(...cells);
        schedule();
    }

    async function undo() {
        const entry = undoStack.pop();
        undoCount.value = undoStack.size;
        if (!entry) return;
        await flush();
        await entry.undo();
        await flush();
    }

    function lineById(allocationId: string): PlanLine | undefined {
        return toValue(plan)?.lines.find((line) => line.id === allocationId);
    }

    /**
     * Runs a call that returns the changed line, merges it, and makes it undoable by restoring the line's weeks.
     */
    async function lineAction(
        line: PlanLine,
        request: () => Promise<{ data: PlanLine }>,
        label: string,
        errorMessage: string
    ) {
        await flush();
        const before = lineById(line.id) ?? line;
        const response = await handleApiRequestNotifications(request, undefined, errorMessage);
        mergeChangedLines([response.data]);
        const restore = restoreLineCells(line.id, before, response.data);
        if (restore.length > 0) {
            pushUndo({ label, undo: () => editCells(restore) }, true);
        }
        refresh();
        return response.data;
    }

    function setTotal(line: PlanLine, totalSeconds: number) {
        return lineAction(
            line,
            () =>
                api.updateAllocation(
                    { total_seconds: totalSeconds },
                    params({ allocation: line.id })
                ),
            `Spread ${Math.round((totalSeconds / 3600) * 100) / 100} h over ${lineName(line)}'s weeks`,
            'Failed to set the total'
        );
    }

    function shift(line: PlanLine, weeks: number) {
        const label = `Moved ${lineName(line)} ${Math.abs(weeks)} week${Math.abs(weeks) === 1 ? '' : 's'} ${weeks > 0 ? 'later' : 'earlier'}`;
        return lineAction(
            line,
            () => api.shiftAllocation({ weeks }, params({ allocation: line.id })),
            label,
            'Failed to shift the line'
        );
    }

    function stretch(line: PlanLine, body: StretchAllocationBody) {
        return lineAction(
            line,
            () => api.stretchAllocation(body, params({ allocation: line.id })),
            `Stretched ${lineName(line)}`,
            'Failed to stretch the line'
        );
    }

    function spread(line: PlanLine) {
        return lineAction(
            line,
            () => api.spreadAllocation(undefined, params({ allocation: line.id })),
            `Spread ${lineName(line)} evenly`,
            'Failed to spread the line'
        );
    }

    async function split(line: PlanLine, body: SplitAllocationBody) {
        await flush();
        const response = await handleApiRequestNotifications(
            () => api.splitAllocation(body, params({ allocation: line.id })),
            'Line split',
            'Failed to split the line'
        );
        mergeChangedLines(response.data);
        refresh();
    }

    async function updateLine(line: PlanLine, body: UpdateAllocationBody, successMessage?: string) {
        await flush();
        const response = await handleApiRequestNotifications(
            () => api.updateAllocation(body, params({ allocation: line.id })),
            successMessage,
            'Failed to update the line'
        );
        mergeChangedLines([response.data]);
        refresh();
        return response.data;
    }

    async function createLine(body: CreateAllocationBody) {
        await flush();
        const response = await handleApiRequestNotifications(
            () => api.createAllocation(body, params({ project: toValue(projectId) })),
            undefined,
            'Failed to add to the plan'
        );
        mergeChangedLines([response.data]);
        refresh();
        queryClient.invalidateQueries({ queryKey: ['projectMembers'] });
        return response.data;
    }

    async function remove(line: PlanLine) {
        await flush();
        const before = lineById(line.id) ?? line;
        await handleApiRequestNotifications(
            () => api.deleteAllocation(undefined, params({ allocation: line.id })),
            undefined,
            'Failed to remove the line'
        );
        updateCache((old) => removeLine(old, line.id));
        pushUndo(
            {
                label: `Removed ${lineName(line)} from the plan`,
                undo: async () => {
                    const restored = await createLine({
                        member_id: before.member_id,
                        role_label: before.role_label,
                        is_tentative: before.is_tentative,
                        note: before.note,
                    });
                    const cells = before.weeks
                        .filter((week) => week.seconds > 0)
                        .map((week) => ({
                            allocation_id: restored.id,
                            week_start: week.week_start,
                            seconds: week.seconds,
                        }));
                    editCells(cells);
                },
            },
            true
        );
        refresh();
    }

    async function updateWindow(body: UpdateProjectPlanBody) {
        const response = await handleApiRequestNotifications(
            () => api.updateProjectPlan(body, params({ project: toValue(projectId) })),
            'Plan updated',
            'Failed to update the plan'
        );
        updateCache((old) => ({ ...old, project: response.data }));
        refresh();
    }

    /**
     * "Shift everyone" (R7 Dates moved): moves every line and the project window by whole weeks. Undo shifts back.
     */
    async function shiftAll(weeks: number, withUndo = true) {
        await flush();
        const response = await handleApiRequestNotifications(
            () => api.shiftProjectPlan({ weeks }, params({ project: toValue(projectId) })),
            undefined,
            'Failed to shift the plan'
        );
        updateCache((old) => ({ ...mergeLines(old, response.data), project: response.project }));
        if (withUndo) {
            const n = Math.abs(weeks);
            pushUndo(
                {
                    label: `Moved everyone ${n} week${n === 1 ? '' : 's'} ${weeks > 0 ? 'later' : 'earlier'}`,
                    undo: () => shiftAll(-weeks, false).then(() => undefined),
                },
                true
            );
        }
        refresh();
        return response;
    }

    /**
     * "Fit to new dates" (R7 Dates moved): stretches each given line over `startsOn`–`endsOn`, keeping its total.
     * One undo entry restores every line's weeks.
     */
    async function fitAll(lines: PlanLine[], startsOn: string, endsOn: string) {
        await flush();
        const restore: PlanCell[] = [];
        try {
            for (const line of lines) {
                const before = lineById(line.id) ?? line;
                const response = await handleApiRequestNotifications(
                    () =>
                        api.stretchAllocation(
                            { starts_on: startsOn, ends_on: endsOn },
                            params({ allocation: line.id })
                        ),
                    undefined,
                    `Failed to fit ${lineName(line)} to the new dates`
                );
                mergeChangedLines([response.data]);
                restore.push(...restoreLineCells(line.id, before, response.data));
            }
        } finally {
            if (restore.length > 0) {
                pushUndo(
                    {
                        label: `Fitted ${lines.length} line${lines.length === 1 ? '' : 's'} to the new dates`,
                        undo: () => editCells(restore),
                    },
                    true
                );
            }
            refresh();
        }
    }

    // Save what is still queued when the tab goes away.
    onScopeDispose(() => {
        void flush();
    });

    return {
        pending,
        saving,
        undoCount,
        editCells,
        flush,
        undo,
        setTotal,
        shift,
        stretch,
        spread,
        split,
        updateLine,
        createLine,
        remove,
        updateWindow,
        shiftAll,
        fitAll,
    };
}

export function lineName(line: Pick<PlanLine, 'member_name' | 'role_label'>): string {
    return line.member_name ?? line.role_label ?? 'Line';
}
