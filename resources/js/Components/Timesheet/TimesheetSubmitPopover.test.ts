import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import TimesheetSubmitPopover from './TimesheetSubmitPopover.vue';
import type { TimesheetDay } from '@/packages/api/src';

const WEEK = [
    '2026-04-13',
    '2026-04-14',
    '2026-04-15',
    '2026-04-16',
    '2026-04-17',
    '2026-04-18',
    '2026-04-19',
];

function day(date: string, status: TimesheetDay['status']): TimesheetDay {
    return { date, status } as TimesheetDay;
}

async function mountOpen(todayDate = '2026-04-15') {
    const wrapper = mount(TimesheetSubmitPopover, {
        attachTo: document.body,
        props: {
            weekDays: WEEK,
            todayDate,
            dayTotals: [3600, 3600, 3600, 3600, 0, 0, 0],
            timesheetDays: {
                '2026-04-13': day('2026-04-13', 'submitted'),
                '2026-04-14': day('2026-04-14', 'approved'),
            },
            approverName: 'Ann',
            formatDuration: (seconds: number) => `${seconds / 3600}h`,
            busy: false,
        },
    });
    await wrapper.get('[data-testid="timesheet_submit_button"]').trigger('click');
    await nextTick();
    return wrapper;
}

describe('TimesheetSubmitPopover', () => {
    it('describes the pending count for screen readers', async () => {
        const wrapper = await mountOpen();
        const button = wrapper.get('[data-testid="timesheet_submit_button"]');
        // Wed 15 has time and is not submitted; Mon/Tue are locked, Thu is after today
        expect(button.text()).toContain('1 day with time not yet submitted');
        wrapper.unmount();
    });

    it('shows locked days unticked, with the reason as the checkbox name', async () => {
        const wrapper = await mountOpen();
        const boxes = Array.from(
            document.body.querySelectorAll<HTMLInputElement>(
                '[data-testid="timesheet_submit_day_checkbox"]'
            )
        );
        expect(boxes).toHaveLength(7);
        expect(boxes[0]!.checked).toBe(false);
        expect(boxes[0]!.disabled).toBe(true);
        expect(boxes[0]!.getAttribute('aria-label')).toContain('Already submitted');
        expect(boxes[1]!.checked).toBe(false);
        expect(boxes[1]!.getAttribute('aria-label')).toContain('Approved: use Ask to reopen');
        // Wed has time up to today, so it is preselected
        expect(boxes[2]!.checked).toBe(true);
        wrapper.unmount();
    });

    it('explains days too far ahead', async () => {
        const wrapper = await mountOpen('2026-04-10');
        const boxes = document.body.querySelectorAll<HTMLInputElement>(
            '[data-testid="timesheet_submit_day_checkbox"]'
        );
        // Today + 7 is Fri 17, so Sat 18 and Sun 19 are too far ahead
        expect(boxes[5]!.getAttribute('aria-label')).toContain('up to 7 days ahead');
        expect(boxes[4]!.disabled).toBe(false);
        wrapper.unmount();
    });
});
