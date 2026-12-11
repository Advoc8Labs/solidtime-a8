import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import type { PlanLine, ProjectPlan } from '@/packages/api/src';
import { usePlanShiftFlow } from './usePlanVersions';

vi.mock('@tanstack/vue-query', () => ({
    useQuery: vi.fn(),
    useQueryClient: () => ({ invalidateQueries: vi.fn() }),
}));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ handleApiRequestNotifications: vi.fn() }),
}));
vi.mock('@/packages/api/src', () => ({ api: {} }));

const H = 3600;

function line(id: string, total: number): PlanLine {
    return {
        id,
        project_id: 'p',
        member_id: id,
        member_name: id,
        member_is_placeholder: false,
        member_job_title: null,
        role_label: null,
        is_tentative: false,
        counts_as_tentative: false,
        note: null,
        sort_order: 0,
        total_seconds: total,
        weeks: [],
        created_at: null,
        updated_at: null,
    };
}

function buildPlan(lines: PlanLine[]): ProjectPlan {
    return {
        project: {
            id: 'p',
            name: 'P',
            is_billable: true,
            starts_on: '2026-11-02',
            ends_on: '2027-02-26',
            plan_status: 'approved',
            approved_at: null,
        },
        weeks: [],
        lines,
        members: [],
        actuals: [],
        totals: { planned_seconds: 0 },
        latest_version: null,
        unsaved_change_count: null,
    };
}

const editor = {
    updateWindow: vi.fn(async () => undefined),
    shiftAll: vi.fn(async () => ({}) as never),
    fitAll: vi.fn(async () => undefined),
};

beforeEach(() => vi.clearAllMocks());

describe('usePlanShiftFlow', () => {
    it('saves the dates directly when the plan has no lines', () => {
        const flow = usePlanShiftFlow(ref(buildPlan([])), editor);
        flow.save({ starts_on: '2026-11-16', ends_on: '2027-03-12' });
        expect(flow.show.value).toBe(false);
        expect(editor.updateWindow).toHaveBeenCalledWith({
            starts_on: '2026-11-16',
            ends_on: '2027-03-12',
        });
    });

    it('shifts everyone by the week delta, without a second save when the window matches', async () => {
        const flow = usePlanShiftFlow(ref(buildPlan([line('a', 10 * H)])), editor);
        flow.save({ starts_on: '2026-11-16', ends_on: '2027-03-12' });
        expect(flow.show.value).toBe(true);
        expect(flow.change.value?.weeks).toBe(2);
        await flow.confirm('shift');
        expect(editor.shiftAll).toHaveBeenCalledWith(2);
        expect(editor.updateWindow).not.toHaveBeenCalled();
        expect(flow.show.value).toBe(false);
    });

    it('saves the exact dates after a shift when they are not whole weeks apart', async () => {
        const flow = usePlanShiftFlow(ref(buildPlan([line('a', 10 * H)])), editor);
        const body = { starts_on: '2026-11-18', ends_on: '2027-03-31' };
        flow.save(body);
        await flow.confirm('shift');
        expect(editor.shiftAll).toHaveBeenCalledWith(2);
        expect(editor.updateWindow).toHaveBeenCalledWith(body);
    });

    it('keeps hours where they are', async () => {
        const flow = usePlanShiftFlow(ref(buildPlan([line('a', 10 * H)])), editor);
        flow.save({ ends_on: '2027-03-12' });
        await flow.confirm('keep');
        expect(editor.updateWindow).toHaveBeenCalledWith({ ends_on: '2027-03-12' });
        expect(editor.shiftAll).not.toHaveBeenCalled();
        expect(editor.fitAll).not.toHaveBeenCalled();
    });

    it('fits the lines with hours into the new window after saving it', async () => {
        const a = line('a', 10 * H);
        const flow = usePlanShiftFlow(ref(buildPlan([a, line('b', 0)])), editor);
        expect(flow.fitCount.value).toBe(1);
        flow.save({ starts_on: '2026-11-02', ends_on: '2027-03-12' });
        await flow.confirm('fit');
        expect(editor.updateWindow).toHaveBeenCalled();
        expect(editor.fitAll).toHaveBeenCalledWith([a], '2026-11-02', '2027-03-12');
    });

    it('keeps the dialog open when the first call fails', async () => {
        editor.shiftAll.mockRejectedValueOnce(new Error('nope'));
        const flow = usePlanShiftFlow(ref(buildPlan([line('a', 10 * H)])), editor);
        flow.save({ starts_on: '2026-11-16', ends_on: '2027-03-12' });
        await flow.confirm('shift');
        expect(flow.show.value).toBe(true);
        expect(flow.busy.value).toBe(false);
    });
});
