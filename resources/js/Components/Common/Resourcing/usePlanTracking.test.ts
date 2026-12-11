import { beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { api } from '@/packages/api/src';
import { usePlanTrackingFixes } from './usePlanTracking';

const invalidateQueries = vi.fn(async () => undefined);
const handleApiRequestNotifications = vi.fn(async <T>(request: () => Promise<T>) => request());

vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: vi.fn(() => 'org-1'),
}));

vi.mock('@tanstack/vue-query', () => ({
    useQueryClient: () => ({ invalidateQueries }),
    useQuery: vi.fn(),
    keepPreviousData: undefined,
}));

vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ handleApiRequestNotifications, addNotification: vi.fn() }),
}));

vi.mock('@/packages/api/src', () => ({
    api: {
        upsertPlanCells: vi.fn(async () => ({ data: [] })),
        stretchAllocation: vi.fn(async () => ({ data: {} })),
        createAllocation: vi.fn(async () => ({ data: {} })),
    },
}));

function setup() {
    const scope = effectScope();
    const fixes = scope.run(() => usePlanTrackingFixes('project-1'))!;
    return { fixes, scope };
}

function invalidatedKeys() {
    return invalidateQueries.mock.calls.map(
        (call) => (call as unknown as [{ queryKey: unknown }])[0].queryKey
    );
}

describe('usePlanTrackingFixes', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('sends upsert_cells to upsertPlanCells and refetches tracking and the plan', async () => {
        const { fixes } = setup();
        const cells = [{ allocation_id: 'a', week_start: '2026-12-14', seconds: 7200 }];
        const result = await fixes.apply('k', {
            kind: 'upsert_cells',
            projectId: 'project-1',
            body: { cells },
        });
        expect(result).toBe(true);
        expect(api.upsertPlanCells).toHaveBeenCalledWith(
            { cells },
            { params: { organization: 'org-1', project: 'project-1' } }
        );
        expect(handleApiRequestNotifications).toHaveBeenCalledWith(
            expect.any(Function),
            'Hours moved in the plan',
            'Failed to apply the fix'
        );
        expect(invalidatedKeys()).toEqual(
            expect.arrayContaining([
                ['project-plan-tracking', 'org-1', 'project-1'],
                ['project-plan', 'org-1', 'project-1'],
            ])
        );
        expect(fixes.pending.value.size).toBe(0);
    });

    it('sends stretch to stretchAllocation with the line id', async () => {
        const { fixes } = setup();
        await fixes.apply('k', {
            kind: 'stretch',
            allocationId: 'line-1',
            body: { ends_on: '2027-02-26' },
        });
        expect(api.stretchAllocation).toHaveBeenCalledWith(
            { ends_on: '2027-02-26' },
            { params: { organization: 'org-1', allocation: 'line-1' } }
        );
    });

    it('sends create_allocation to createAllocation and refreshes project members', async () => {
        const { fixes } = setup();
        await fixes.apply('k', {
            kind: 'create_allocation',
            projectId: 'project-1',
            body: { member_id: 'm', total_seconds: 3600 },
        });
        expect(api.createAllocation).toHaveBeenCalledWith(
            { member_id: 'm', total_seconds: 3600 },
            { params: { organization: 'org-1', project: 'project-1' } }
        );
        expect(invalidatedKeys()).toContainEqual(['projectMembers']);
    });

    it('keeps one request per item while it is pending, and still refetches after an error', async () => {
        const { fixes } = setup();
        let resolve: () => void = () => undefined;
        vi.mocked(api.upsertPlanCells).mockImplementationOnce(
            () => new Promise((done) => (resolve = () => done({ data: [] } as never)))
        );
        const call = { kind: 'upsert_cells' as const, projectId: 'project-1', body: { cells: [] } };
        const first = fixes.apply('k', call);
        expect(fixes.pending.value.has('k')).toBe(true);
        expect(await fixes.apply('k', call)).toBe(false);
        resolve();
        await first;
        expect(api.upsertPlanCells).toHaveBeenCalledTimes(1);

        handleApiRequestNotifications.mockRejectedValueOnce(new Error('nope'));
        expect(await fixes.apply('k', call)).toBe(false);
        expect(invalidatedKeys()).toContainEqual(['project-plan-tracking', 'org-1', 'project-1']);
    });

    it('does nothing for links and open-in-plan', async () => {
        const { fixes } = setup();
        expect(await fixes.apply('k', { kind: 'open_plan', allocationId: 'a' })).toBe(false);
        expect(await fixes.apply('k', { kind: 'find_someone', query: '?role=x' })).toBe(false);
        expect(invalidateQueries).not.toHaveBeenCalled();
    });
});
