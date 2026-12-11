import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import type { PlanDiff, PlanLine, PlanVersionDetail, ProjectPlan } from '@/packages/api/src';
import PlanVersionBanner from './PlanVersionBanner.vue';
import PlanChangeDialog from './PlanChangeDialog.vue';
import PlanShiftDialog from './PlanShiftDialog.vue';
import { planWindowChange } from './planVersions';

const H = 3600;

const permissions = vi.hoisted(() => ({ approve: true, plan: true }));
const actions = vi.hoisted(() => ({
    approve: vi.fn(async () => ({})),
    discard: vi.fn(async () => ({ data: [], version: { number: 1 } })),
    saveChange: vi.fn(async () => ({ number: 2 })),
    fetchLiveDiff: vi.fn(),
    updateSignoff: vi.fn(),
}));
const addNotification = vi.hoisted(() => vi.fn());

vi.mock('@/utils/permissions', () => ({
    canApproveResourcing: () => permissions.approve,
    canPlanResourcing: () => permissions.plan,
}));

vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ addNotification }),
}));

vi.mock('./usePlanVersions', () => ({
    usePlanVersionActions: () => actions,
}));

/** Renders the modal's slots inline while shown, without the portal. */
const DialogModalStub = defineComponent({
    props: { show: Boolean },
    emits: ['close', 'submit'],
    setup(props, { slots }) {
        return () =>
            props.show
                ? h('div', { 'data-stub': 'dialog' }, [
                      slots.title?.(),
                      slots.content?.(),
                      slots.footer?.(),
                  ])
                : null;
    },
});

const global = { stubs: { DialogModal: DialogModalStub } };

function line(id: string): PlanLine {
    return {
        id,
        project_id: 'p',
        member_id: 'm',
        member_name: 'Sam',
        member_is_placeholder: false,
        member_job_title: null,
        role_label: null,
        is_tentative: false,
        counts_as_tentative: false,
        note: null,
        sort_order: 0,
        total_seconds: 40 * H,
        weeks: [{ week_start: '2026-12-07', seconds: 40 * H }],
        created_at: null,
        updated_at: null,
    };
}

function buildPlan(approved: boolean, unsaved: number | null = null): ProjectPlan {
    return {
        project: {
            id: 'p',
            name: 'P',
            is_billable: true,
            starts_on: '2026-11-02',
            ends_on: '2027-02-26',
            plan_status: approved ? 'approved' : 'estimate',
            approved_at: null,
        },
        weeks: [],
        lines: [line('a')],
        members: [],
        actuals: [],
        totals: { planned_seconds: 64 * H },
        latest_version: approved
            ? {
                  id: 'v1',
                  number: 1,
                  kind: 'change',
                  reason: 'r',
                  client_signoff: 'not_needed',
                  total_seconds: 40 * H,
                  created_by_member_id: null,
                  created_by_name: null,
                  created_at: null,
              }
            : null,
        unsaved_change_count: unsaved,
    };
}

function diff(): PlanDiff {
    return {
        change_count: 2,
        added_count: 1,
        removed_count: 0,
        changed_count: 1,
        total_seconds_before: 40 * H,
        total_seconds_after: 64 * H,
        total_seconds_delta: 24 * H,
        lines: [
            {
                id: 'a',
                change: 'changed',
                member_id: 'm',
                member_name: 'Sam Okafor',
                role_label: null,
                changed_fields: ['weeks'],
                seconds_before: 40 * H,
                seconds_after: 56 * H,
                seconds_delta: 16 * H,
                weeks: { '2026-12-07': 16 * H },
                before: null,
                after: null,
            },
            {
                id: 'b',
                change: 'added',
                member_id: 'n',
                member_name: 'Jordan Ruiz',
                role_label: null,
                changed_fields: [],
                seconds_before: 0,
                seconds_after: 8 * H,
                seconds_delta: 8 * H,
                weeks: { '2026-12-14': 8 * H },
                before: null,
                after: null,
            },
        ],
    };
}

beforeEach(() => {
    permissions.approve = true;
    permissions.plan = true;
    vi.clearAllMocks();
});

describe('PlanVersionBanner', () => {
    function mountBanner(plan: ProjectPlan, flush = vi.fn(async () => undefined)) {
        return mount(PlanVersionBanner, {
            props: { plan, showMoney: false, formatMoney: String, flush },
            global: { stubs: { DialogModal: DialogModalStub, PlanChangeDialog: true } },
        });
    }

    it('offers approval with a confirm step', async () => {
        const flush = vi.fn(async () => undefined);
        const wrapper = mountBanner(buildPlan(false), flush);
        expect(wrapper.text()).toContain('This plan is an estimate.');
        await wrapper.get('[data-testid="plan_approve"]').trigger('click');
        expect(wrapper.get('[data-testid="plan_approve_dialog"]').text()).toContain(
            'baseline (v0)'
        );
        expect(actions.approve).not.toHaveBeenCalled();
        await wrapper.get('[data-testid="plan_approve_confirm"]').trigger('click');
        await flushPromises();
        expect(flush).toHaveBeenCalled();
        expect(actions.approve).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-testid="plan_approve_dialog"]').exists()).toBe(false);
    });

    it('does not offer approval without the permission', () => {
        permissions.approve = false;
        const wrapper = mountBanner(buildPlan(false));
        expect(wrapper.find('[data-testid="plan_version_banner"]').exists()).toBe(false);
    });

    it('shows unsaved changes and discards after confirming', async () => {
        const wrapper = mountBanner(buildPlan(true, 4));
        expect(wrapper.text()).toContain('4 changes since v1 · +24 h');
        expect(wrapper.find('[data-testid="plan_save_change"]').exists()).toBe(true);
        await wrapper.get('[data-testid="plan_discard"]').trigger('click');
        const dialog = wrapper.get('[data-testid="plan_discard_dialog"]');
        expect(dialog.text()).toContain('back to v1');
        expect(dialog.text()).toContain('lines added since v1 are removed');
        await wrapper.get('[data-testid="plan_discard_confirm"]').trigger('click');
        await flushPromises();
        expect(actions.discard).toHaveBeenCalledTimes(1);
        expect(addNotification).toHaveBeenCalledWith('success', 'Changes discarded. Back to v1.');
    });

    it('hides the banner when nothing changed', () => {
        const wrapper = mountBanner(buildPlan(true, 0));
        expect(wrapper.find('[data-testid="plan_version_banner"]').exists()).toBe(false);
    });

    it('hides Save as change without approve permission', () => {
        permissions.approve = false;
        const wrapper = mountBanner(buildPlan(true, 2));
        expect(wrapper.find('[data-testid="plan_save_change"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="plan_discard"]').exists()).toBe(true);
    });
});

describe('PlanChangeDialog', () => {
    async function openDialog() {
        actions.fetchLiveDiff.mockResolvedValue({ diff: diff() } as unknown as PlanVersionDetail);
        const wrapper = mount(PlanChangeDialog, {
            props: { plan: buildPlan(true, 2), showMoney: false, formatMoney: String, show: false },
            global,
        });
        await wrapper.setProps({ show: true });
        await flushPromises();
        return wrapper;
    }

    it('lists the live changes and needs a reason', async () => {
        const wrapper = await openDialog();
        expect(actions.fetchLiveDiff).toHaveBeenCalledWith('v1');
        expect(wrapper.text()).toContain('Save as change 2');
        const rows = wrapper.findAll('[data-testid="plan_diff_row"]');
        expect(rows.map((row) => row.attributes('data-change'))).toEqual(['added', 'changed']);
        expect(rows[0]!.text()).toContain('Jordan Ruiz');
        expect(rows[0]!.text()).toContain('+8 h');
        expect(rows[1]!.text()).toContain('40 h → 56 h');
        expect(wrapper.get('[data-testid="plan_diff_total"]').text()).toContain('+24 h');

        const save = wrapper.get('[data-testid="plan_change_save"]');
        expect(save.attributes('disabled')).toBeDefined();
        await wrapper.get('[data-testid="plan_change_reason"]').setValue('  Extra onsite day ');
        await wrapper.get('[data-testid="plan_change_signoff_pending"]').setValue(true);
        expect(save.attributes('disabled')).toBeUndefined();
        await save.trigger('click');
        await flushPromises();
        expect(actions.saveChange).toHaveBeenCalledWith({
            reason: 'Extra onsite day',
            client_signoff: 'pending',
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Saved as change 2');
        expect(wrapper.emitted('update:show')?.at(-1)).toEqual([false]);
    });
});

describe('PlanShiftDialog', () => {
    function mountDialog(body: { starts_on?: string | null; ends_on?: string | null }) {
        const change = planWindowChange(buildPlan(false).project, body);
        return mount(PlanShiftDialog, {
            props: { change, fitCount: 3, show: false },
            global,
        });
    }

    it('defaults to Shift and shows the week delta', async () => {
        const wrapper = mountDialog({ starts_on: '2026-11-16', ends_on: '2027-03-12' });
        await wrapper.setProps({ show: true });
        await nextTick();
        expect(wrapper.text()).toContain('Project moved 2 weeks later');
        expect(wrapper.get('[data-testid="plan_shift_weeks"]').text()).toBe('2 weeks later');
        expect(
            (wrapper.get('[data-testid="plan_shift_shift"]').element as HTMLInputElement).checked
        ).toBe(true);
        await wrapper.get('[data-testid="plan_shift_confirm"]').trigger('click');
        expect(wrapper.emitted('confirm')).toEqual([['shift']]);
    });

    it('defaults to Keep when only the end moved and can fit', async () => {
        const wrapper = mountDialog({ ends_on: '2027-03-12' });
        await wrapper.setProps({ show: true });
        await nextTick();
        const shift = wrapper.get('[data-testid="plan_shift_shift"]').element as HTMLInputElement;
        expect(shift.disabled).toBe(true);
        expect(
            (wrapper.get('[data-testid="plan_shift_keep"]').element as HTMLInputElement).checked
        ).toBe(true);
        await wrapper.get('[data-testid="plan_shift_fit"]').setValue(true);
        expect(wrapper.text()).toContain('Fit plan');
        await wrapper.get('[data-testid="plan_shift_confirm"]').trigger('click');
        expect(wrapper.emitted('confirm')).toEqual([['fit']]);
    });
});
