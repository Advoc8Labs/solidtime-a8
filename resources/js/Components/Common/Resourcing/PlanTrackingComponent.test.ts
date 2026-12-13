import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { computed, nextTick, ref } from 'vue';
import type { PlanLine, ProjectPlanTracking } from '@/packages/api/src';
import PlanTracking from './PlanTracking.vue';

const H = 3600;

const apply = vi.fn(async () => true);
const pending = ref(new Set<string>());
const tracking = ref<ProjectPlanTracking | null>(null);
const lines = ref<PlanLine[]>([]);
const permissions = { plan: true, costs: false };

vi.mock('@/utils/permissions', () => ({
    canPlanResourcing: () => permissions.plan,
    canViewResourcingCosts: () => permissions.costs,
}));

vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: vi.fn(() => 'org-1'),
}));

vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({ organization: ref(null) }),
}));

vi.mock('@/utils/money', () => ({
    getOrganizationCurrencyString: () => 'EUR',
}));

vi.mock('./usePlanTracking', () => ({
    usePlanTrackingQuery: () => ({
        tracking: computed(() => tracking.value),
        isLoading: ref(false),
        isError: ref(false),
        isFetching: ref(false),
    }),
    usePlanTrackingFixes: () => ({ pending, apply, refresh: vi.fn() }),
}));

vi.mock('./useProjectPlan', () => ({
    useProjectPlanQuery: () => ({
        plan: computed(() => ({ lines: lines.value })),
    }),
}));

function planLine(weeks: Record<string, number>): PlanLine {
    const entries = Object.entries(weeks).map(([week_start, seconds]) => ({ week_start, seconds }));
    return {
        id: 'line-maya',
        project_id: 'project',
        member_id: 'member-maya',
        member_name: 'Maya Chen',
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

function buildTracking(overrides: Partial<ProjectPlanTracking> = {}): ProjectPlanTracking {
    return {
        project: {
            id: 'project',
            name: 'Project',
            is_billable: true,
            starts_on: '2026-11-30',
            ends_on: '2027-02-26',
            plan_status: 'approved',
            approved_at: null,
        },
        compare: 'latest',
        compared_to: 'live',
        version: null,
        has_baseline: false,
        current_week: '2026-12-07',
        status: 'on_track',
        sentence: 'On track · 3 things need attention',
        kpis: {
            plan_to_date_seconds: 60 * H,
            actual_to_date_seconds: 66 * H,
            total_plan_seconds: 300 * H,
            remaining_seconds: 234 * H,
            projected_finish_seconds: 306 * H,
        },
        variance: { percent: 10, threshold: 10, status: 'on_track', flagged: false },
        attention: [
            {
                type: 'over_capacity',
                allocation_id: 'line-maya',
                member_id: 'member-maya',
                member_name: 'Maya Chen',
                role_label: null,
                weeks: ['2026-12-07'],
                detail: 'Over capacity in 1 week by 6h',
                fix: {
                    action: 'upsert_cells',
                    params: {
                        cells: [
                            {
                                allocation_id: 'line-maya',
                                week_start: '2026-12-07',
                                seconds: 34 * H,
                            },
                            {
                                allocation_id: 'line-maya',
                                week_start: '2026-12-14',
                                seconds: 16 * H,
                            },
                        ],
                    },
                },
            },
            {
                type: 'unplanned_time',
                allocation_id: null,
                member_id: 'member-nina',
                member_name: 'Nina Park',
                role_label: null,
                weeks: ['2026-11-30'],
                detail: '6h logged without a plan line',
                fix: {
                    action: 'create_allocation',
                    params: {
                        member_id: 'member-nina',
                        total_seconds: 6 * H,
                        starts_on: '2026-11-30',
                        ends_on: '2026-12-06',
                    },
                },
            },
            {
                type: 'under_burn',
                allocation_id: 'line-priya',
                member_id: 'member-priya',
                member_name: 'Priya Shah',
                role_label: null,
                weeks: ['2026-11-30'],
                detail: 'Logged under half of the plan in 2 weeks',
                fix: { action: 'open_row_menu', params: { allocation_id: 'line-priya' } },
            },
        ],
        weeks: [
            { week_start: '2026-11-30', planned_seconds: 30 * H, actual_seconds: 33 * H },
            { week_start: '2026-12-07', planned_seconds: 30 * H, actual_seconds: 33 * H },
        ],
        people: [
            {
                allocation_id: 'line-maya',
                member_id: 'member-maya',
                name: 'Maya Chen',
                role_label: null,
                planned_total: 200 * H,
                planned_to_date: 40 * H,
                actual_to_date: 60 * H,
                variance: 20 * H,
                status: 'ahead',
            },
            {
                allocation_id: null,
                member_id: 'member-nina',
                name: 'Nina Park',
                role_label: null,
                planned_total: 0,
                planned_to_date: 0,
                actual_to_date: 6 * H,
                variance: 6 * H,
                status: 'unplanned',
            },
        ],
        ...overrides,
    };
}

function mountTracking() {
    return mount(PlanTracking, {
        props: { projectId: 'project' },
        global: {
            stubs: {
                PlanTrackingChart: true,
                Select: true,
                SelectContent: true,
                SelectItem: true,
                SelectTrigger: true,
                SelectValue: true,
            },
        },
    });
}

describe('PlanTracking', () => {
    beforeEach(() => {
        apply.mockClear();
        permissions.plan = true;
        permissions.costs = false;
        pending.value = new Set();
        tracking.value = buildTracking();
        lines.value = [planLine({ '2026-12-07': 40 * H, '2026-12-14': 10 * H })];
    });

    it('shows the sentence, the fallback notice and the four KPI cards', () => {
        const wrapper = mountTracking();
        expect(wrapper.get('[data-testid="tracking_sentence"]').text()).toBe(
            'On track · 3 things need attention'
        );
        expect(wrapper.get('[data-testid="tracking_compare_notice"]').text()).toBe(
            'No approved version yet, comparing with the live plan'
        );
        const kpis = wrapper.get('[data-testid="tracking_kpis"]').text();
        expect(kpis).toContain('Plan to date');
        expect(kpis).toContain('66 h');
        expect(kpis).toContain('+10% vs plan to date');
        expect(kpis).toContain('6 h over the 300 h plan');
        expect(wrapper.find('[data-testid="tracking_show_money"]').exists()).toBe(false);
    });

    it('labels fixes from their action and applies API fixes', async () => {
        const wrapper = mountTracking();
        const buttons = wrapper.findAll('[data-testid="tracking_fix"]');
        expect(buttons.map((button) => button.text())).toEqual([
            'Move 6h to next week',
            'Add to plan',
            'Open in plan',
        ]);
        await buttons[0]!.trigger('click');
        expect(apply).toHaveBeenCalledWith('over_capacity:line-maya', {
            kind: 'upsert_cells',
            projectId: 'project',
            body: {
                cells: [
                    { allocation_id: 'line-maya', week_start: '2026-12-07', seconds: 34 * H },
                    { allocation_id: 'line-maya', week_start: '2026-12-14', seconds: 16 * H },
                ],
            },
        });
    });

    it('opens the plan tab for "Open in plan" without calling the API', async () => {
        const wrapper = mountTracking();
        await wrapper.findAll('[data-testid="tracking_fix"]')[2]!.trigger('click');
        expect(apply).not.toHaveBeenCalled();
        expect(wrapper.emitted('open-plan')).toEqual([['line-priya']]);
    });

    it('flags unplanned people with an add-to-plan button', async () => {
        const wrapper = mountTracking();
        const rows = wrapper.findAll('[data-testid="tracking_person"]');
        expect(rows[1]!.text()).toContain('not on plan');
        const variance = rows[0]!.get('[data-testid="tracking_person_variance"]');
        expect(variance.text()).toBe('+20 h');
        expect(variance.classes()).toContain('text-amber-500');
        await rows[1]!.get('[data-testid="tracking_person_add"]').trigger('click');
        expect(apply).toHaveBeenCalledWith(
            'unplanned_time:member-nina',
            expect.objectContaining({ kind: 'create_allocation' })
        );
    });

    it('shows the button as pending while its fix runs', async () => {
        pending.value = new Set(['over_capacity:line-maya']);
        const wrapper = mountTracking();
        await nextTick();
        const first = wrapper.findAll('[data-testid="tracking_fix"]')[0]!;
        expect(first.attributes('disabled')).toBeDefined();
    });

    it('hides fix buttons without the plan permission but keeps the list', () => {
        permissions.plan = false;
        const wrapper = mountTracking();
        expect(wrapper.findAll('[data-testid="tracking_attention_item"]')).toHaveLength(3);
        expect(wrapper.find('[data-testid="tracking_fix"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="tracking_person_add"]').exists()).toBe(false);
    });

    it('says calmly when nothing needs attention', () => {
        tracking.value = buildTracking({ attention: [], sentence: 'On track' });
        const wrapper = mountTracking();
        expect(wrapper.get('[data-testid="tracking_attention_empty"]').text()).toBe(
            'Nothing needs attention.'
        );
    });

    it('offers Show $ only with costs and money in the response', async () => {
        permissions.costs = true;
        localStorage.removeItem('resourcing-plan-show-money');
        tracking.value = buildTracking({
            money: {
                planned_billable: 3000000,
                actual_billable: 660000,
                planned_cost: 1500000,
                actual_cost: 300000,
                planned_billable_to_date: 1200000,
                planned_cost_to_date: 600000,
                margin: 360000,
                planned_margin: 1500000,
            },
        });
        const wrapper = mountTracking();
        const toggle = wrapper.get('[data-testid="tracking_show_money"]');
        expect(wrapper.find('[data-testid="tracking_money_kpis"]').exists()).toBe(false);
        await toggle.setValue(true);
        expect(wrapper.get('[data-testid="tracking_money_kpis"]').text()).toContain('55%');
        expect(localStorage.getItem('resourcing-plan-show-money')).toBe('true');
        localStorage.removeItem('resourcing-plan-show-money');
    });
});
