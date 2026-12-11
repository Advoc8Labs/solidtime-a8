import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import type { PlanLine, ProjectPlan } from '@/packages/api/src';
import PlanGrid from './PlanGrid.vue';
import { periodsForPage } from './planGrid';

const H = 3600;

function line(id: string, memberId: string | null, weeks: Record<string, number>): PlanLine {
    const entries = Object.entries(weeks).map(([week_start, seconds]) => ({ week_start, seconds }));
    return {
        id,
        project_id: 'project',
        member_id: memberId,
        member_name: memberId ? `Person ${id}` : null,
        member_is_placeholder: memberId ? false : null,
        member_job_title: null,
        role_label: memberId ? null : 'Designer',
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

function memberWeek(capacity: number, firm: number, leaveDays = 0) {
    return {
        capacity_seconds: capacity,
        working_days: 5,
        available_days: 5 - leaveDays,
        leave_days: leaveDays,
        holiday_days: 0,
        firm_seconds: firm,
        tentative_seconds: 0,
        unplanned_actual_seconds: 0,
    };
}

function buildPlan(): ProjectPlan {
    return {
        project: {
            id: 'project',
            name: 'Project',
            is_billable: true,
            starts_on: '2026-12-07',
            ends_on: '2027-02-26',
            plan_status: 'none',
            approved_at: null,
        },
        weeks: [],
        lines: [
            line('a', 'member-a', { '2026-12-07': 8 * H, '2026-12-14': 20 * H }),
            line('b', null, {}),
        ],
        members: [
            {
                member_id: 'member-a',
                name: 'Person a',
                is_placeholder: false,
                employment_type: 'fte',
                weeks: {
                    '2026-12-07': memberWeek(40 * H, 8 * H),
                    '2026-12-14': memberWeek(16 * H, 20 * H),
                    '2026-12-21': memberWeek(0, 0, 5),
                },
            },
        ],
        actuals: [],
        totals: { planned_seconds: 28 * H },
        latest_version: null,
        unsaved_change_count: null,
    };
}

function mountGrid(readonly = false) {
    return mount(PlanGrid, {
        attachTo: document.body,
        props: {
            plan: buildPlan(),
            periods: periodsForPage('weeks', '2026-12-07'),
            mode: 'weeks',
            pending: new Map(),
            readonly,
            showMoney: false,
            currentWeek: '2026-12-07',
            formatMoney: (cents: number) => String(cents),
        },
        global: { stubs: { PlanRowMenu: true, Popover: true } },
    });
}

describe('PlanGrid', () => {
    it('starts editing on a digit and commits on Enter', async () => {
        const wrapper = mountGrid();
        const cell = wrapper.get('[data-cell="1:2"]');
        await cell.trigger('keydown', { key: '6' });
        await nextTick();
        const input = wrapper.get('[data-testid="plan_cell_input"]');
        expect((input.element as HTMLInputElement).value).toBe('6');
        await input.trigger('keydown', { key: 'Enter' });

        expect(wrapper.emitted('edit')?.[0]?.[0]).toEqual([
            { allocation_id: 'b', week_start: '2026-12-21', seconds: 6 * H },
        ]);
        wrapper.unmount();
    });

    it('cancels on Escape without saving', async () => {
        const wrapper = mountGrid();
        await wrapper.get('[data-cell="0:0"]').trigger('keydown', { key: 'Enter' });
        await nextTick();
        const input = wrapper.get('[data-testid="plan_cell_input"]');
        await input.setValue('12');
        await input.trigger('keydown', { key: 'Escape' });
        expect(wrapper.emitted('edit')).toBeUndefined();
        expect(wrapper.find('[data-testid="plan_cell_input"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('fills a shift-click range with one value', async () => {
        const wrapper = mountGrid();
        await wrapper.get('[data-cell="0:3"]').trigger('mousedown');
        await wrapper.get('[data-cell="1:4"]').trigger('mousedown', { shiftKey: true });
        await wrapper.get('[data-cell="1:4"]').trigger('keydown', { key: '4' });
        await nextTick();
        await wrapper.get('[data-testid="plan_cell_input"]').trigger('keydown', { key: 'Enter' });

        const [cells, options] = wrapper.emitted('edit')![0]!;
        expect(cells).toEqual([
            { allocation_id: 'a', week_start: '2026-12-28', seconds: 4 * H },
            { allocation_id: 'a', week_start: '2027-01-04', seconds: 4 * H },
            { allocation_id: 'b', week_start: '2026-12-28', seconds: 4 * H },
            { allocation_id: 'b', week_start: '2027-01-04', seconds: 4 * H },
        ]);
        expect(options).toMatchObject({ toast: true });
        wrapper.unmount();
    });

    it('sets a total from the Total column', async () => {
        const wrapper = mountGrid();
        await wrapper.get('[data-cell="0:-1"]').trigger('keydown', { key: '1' });
        await nextTick();
        const input = wrapper.get('[data-testid="plan_cell_input"]');
        await input.setValue('120');
        await input.trigger('keydown', { key: 'Enter' });
        const [lineArg, seconds] = wrapper.emitted('set-total')![0]!;
        expect((lineArg as PlanLine).id).toBe('a');
        expect(seconds).toBe(120 * H);
        wrapper.unmount();
    });

    it('marks over-capacity and leave weeks', () => {
        const wrapper = mountGrid();
        expect(wrapper.get('[data-cell="0:0"]').attributes('data-over')).toBeUndefined();
        expect(wrapper.get('[data-cell="0:1"]').attributes('data-over')).toBe('true');
        expect(wrapper.get('[data-cell="0:2"]').attributes('data-leave')).toBe('true');
        expect(wrapper.get('[data-testid="plan_grand_total"]').text()).toBe('28');
        wrapper.unmount();
    });

    it('does not edit when read-only', async () => {
        const wrapper = mountGrid(true);
        await wrapper.get('[data-cell="0:0"]').trigger('keydown', { key: '5' });
        await nextTick();
        expect(wrapper.find('[data-testid="plan_cell_input"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Pick a person');
        wrapper.unmount();
    });
});
