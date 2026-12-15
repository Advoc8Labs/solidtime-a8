import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import type { UtilizationMonth, UtilizationPerson, UtilizationReport } from '@/packages/api/src';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import UtilizationTable from './UtilizationTable.vue';

const H = 3600;

function month(overrides: Partial<UtilizationMonth> = {}): UtilizationMonth {
    return {
        capacity_seconds: 160 * H,
        target_seconds: 128 * H,
        planned_billable_seconds: 0,
        planned_internal_seconds: 0,
        planned_tentative_seconds: 0,
        actual_billable_seconds: 0,
        actual_non_billable_seconds: 0,
        actual_internal_seconds: 0,
        utilization: null,
        planned_utilization: null,
        variance: null,
        contract_cap_used_seconds: null,
        flags: [],
        ...overrides,
    };
}

function person(overrides: Partial<UtilizationPerson> = {}): UtilizationPerson {
    return {
        member_id: 'sam',
        name: 'Sam Carter',
        job_title: 'Designer',
        department: 'Creative',
        employment_type: 'fte',
        is_placeholder: false,
        target: 80,
        target_source: 'job_title',
        contract_cap: null,
        plan_accuracy: null,
        months: {},
        ...overrides,
    };
}

const report: UtilizationReport = {
    months: ['2026-11', '2026-12', '2027-01'],
    current_month: '2026-12',
    people: [
        person({
            months: {
                '2026-11': month({ utilization: 85, flags: ['off_plan'] }),
                '2026-12': month({
                    utilization: 30,
                    utilization_to_date: 72,
                    planned_utilization: 75,
                }),
                '2027-01': month({ planned_utilization: 40, planned_tentative_seconds: 12 * H }),
            },
        }),
        person({
            member_id: 'kim',
            name: 'Kim Lee',
            department: null,
            employment_type: 'freelance',
            target: null,
            target_source: null,
            contract_cap: { seconds: 100 * H, period: 'month' },
            months: {
                '2026-12': month({ target_seconds: null, contract_cap_used_seconds: 95 * H }),
            },
        }),
    ],
    totals: {
        '2026-12': month({ utilization: 30, planned_utilization: 75 }),
    },
};

function mountTable() {
    return mount(UtilizationTable, {
        props: { report, months: report.months, loading: false, selected: null },
    });
}

describe('UtilizationTable', () => {
    it('renders people grouped by department with month cells', () => {
        const wrapper = mountTable();
        const text = wrapper.text();
        expect(text).toContain('Creative');
        expect(text).toContain('No department');
        expect(wrapper.findAll('[data-testid="utilization_row"]')).toHaveLength(2);

        const cells = wrapper
            .find('[data-member-id="sam"]')
            .findAll('[data-testid="utilization_cell"]');
        expect(cells.map((cell) => cell.attributes('data-tone'))).toEqual([
            'green',
            'amber',
            'red',
        ]);
        expect(cells[0]?.find('[data-flag="off_plan"]').exists()).toBe(true);
        // A8: the current month shows the figure to date and is coloured by it
        expect(cells[1]?.text()).toContain('72%');
        expect(cells[1]?.text()).toContain('plan 75%');
        expect(cells[1]?.attributes('aria-label')).toContain(
            'Utilized 72% to date · 30% of full month'
        );
        expect(cells[2]?.text()).toContain('+12 h tent.');
    });

    it('shows the target, the cap bar and the totals row', () => {
        const wrapper = mountTable();
        const targets = wrapper.findAll('[data-testid="utilization_target"]');
        expect(targets[0]?.text()).toBe('Target 80%');
        const hints = wrapper.findAllComponents(Hint).map((hint) => hint.props('text'));
        expect(hints).toContain('80%: default for the job title Designer');
        expect(hints).toContain('Completed month, more than 10 points under target.');
        expect(targets[1]?.text()).toBe('No target');
        expect(wrapper.find('[data-testid="utilization_cap"]').text()).toContain('cap 95%');
        expect(wrapper.find('[data-testid="utilization_cap"]').attributes('title')).toBeUndefined();
        expect(wrapper.find('[data-testid="utilization_totals"]').text()).toContain('30%');
        expect(wrapper.findAll('[data-testid="utilization_sparkline"]')).toHaveLength(2);
    });

    it('uses the amber points of the organization in the under target hint', () => {
        const wrapper = mount(UtilizationTable, {
            props: {
                report,
                months: report.months,
                loading: false,
                selected: null,
                amberPoints: 5,
            },
        });
        const hints = wrapper.findAllComponents(Hint).map((hint) => hint.props('text'));
        expect(hints).toContain('Completed month, more than 5 points under target.');
    });

    it('emits the person and month of a clicked cell', async () => {
        const wrapper = mountTable();
        await wrapper.find('[data-member-id="sam"] [data-month="2027-01"]').trigger('click');
        const event = wrapper.emitted('select')?.[0];
        expect((event?.[0] as UtilizationPerson).member_id).toBe('sam');
        expect(event?.[1]).toBe('2027-01');
    });
});
