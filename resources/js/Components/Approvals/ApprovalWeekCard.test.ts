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

function day(
    id: string,
    date: string,
    status: TimesheetDayStatus,
    overrides: Partial<TimesheetDay> = {}
): TimesheetDay {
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
        reopen_requested_at: null,
        reopen_request_message: null,
        ...overrides,
    };
}

function mountCard(tab: TimesheetDayStatus, overrides: Partial<TimesheetDay> = {}) {
    const days = [day('a', '2026-12-14', tab, overrides), day('b', '2026-12-15', tab)];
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

    it('says that returned days wait for the person', () => {
        const wrapper = mountCard('returned');

        expect(wrapper.get('[data-testid="approval_waiting"]').text()).toBe(
            'Waiting for Jo to fix and resubmit.'
        );
        expect(mountCard('approved').find('[data-testid="approval_waiting"]').exists()).toBe(false);
    });

    it('shows an open reopen request with the message', () => {
        const wrapper = mountCard('approved', {
            reopen_requested_at: '2026-12-15T09:00:00Z',
            reopen_request_message: 'Forgot the client call',
        });

        expect(wrapper.find('[data-testid="approval_reopen_requested"]').exists()).toBe(true);
        const requests = wrapper.findAll('[data-testid="approval_day_reopen_request"]');
        expect(requests).toHaveLength(1);
        expect(requests[0]!.text()).toBe('“Forgot the client call”');
    });

    it('shows the return comment outside the toggle, where it can take focus', () => {
        const wrapper = mountCard('returned', { comment: 'Move the kickoff to Acme' });

        const comment = wrapper.get('[data-testid="approval_day_comment"]');
        expect(comment.text()).toBe('“Move the kickoff to Acme”');
        expect(comment.element.closest('button')).toBeNull();
        expect(comment.element.closest('[tabindex="0"]')).not.toBeNull();
    });
});
