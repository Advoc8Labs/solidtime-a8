import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { ref } from 'vue';
import type { TimesheetDay, TimesheetDayStatus } from '@/packages/api/src';
import { groupTimesheetDays } from '@/utils/timesheet/useTimesheetApproval';
import ApprovalWeekCard from './ApprovalWeekCard.vue';

// The entries of a day load only when it is expanded; these tests never expand one
vi.mock('@/utils/timesheet/useTimesheetApproval', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/utils/timesheet/useTimesheetApproval')>()),
    useTimesheetApprovalEntriesQuery: () => ({ data: ref([]), isLoading: ref(false) }),
}));

function day(id: string, date: string, status: TimesheetDayStatus): TimesheetDay {
    return {
        id,
        member_id: 'jo',
        member_name: 'Jo',
        date,
        status,
        tracked_seconds: 3600,
        submitted_at: '2026-12-14T17:00:00Z',
        reviewed_at: null,
        reviewed_by_name: null,
        comment: null,
    };
}

function mountCard(tab: TimesheetDayStatus) {
    const days = [day('a', '2026-12-14', tab), day('b', '2026-12-15', tab)];
    return mount(ApprovalWeekCard, {
        props: {
            group: groupTimesheetDays(days)[0]!,
            tab,
            busy: false,
            formatDuration: (seconds: number) => `${seconds / 3600}h`,
        },
    });
}

describe('ApprovalWeekCard', () => {
    it('offers approve and return, not reopen, for submitted days', () => {
        const wrapper = mountCard('submitted');

        expect(wrapper.find('[data-testid="approval_approve_week"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="approval_return_week"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="approval_reopen_week"]').exists()).toBe(false);
    });

    it('offers only reopen for approved days', async () => {
        const wrapper = mountCard('approved');

        expect(wrapper.find('[data-testid="approval_approve_week"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="approval_return_week"]').exists()).toBe(false);

        await wrapper.get('[data-testid="approval_reopen_week"]').trigger('click');
        const reopened = wrapper.emitted('reopen')![0]![0] as TimesheetDay[];
        expect(reopened.map((d) => d.id)).toEqual(['a', 'b']);

        await wrapper.findAll('[data-testid="approval_reopen_day"]')[1]!.trigger('click');
        const reopenedDay = wrapper.emitted('reopen')![1]![0] as TimesheetDay[];
        expect(reopenedDay.map((d) => d.id)).toEqual(['b']);
    });

    it('offers no action for returned days', () => {
        const wrapper = mountCard('returned');

        expect(
            wrapper
                .findAll('button[data-testid^="approval_"]')
                .map((b) => b.attributes('data-testid'))
        ).toEqual(['approval_day_toggle', 'approval_day_toggle']);
    });
});
