import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import TimesheetHeader from './TimesheetHeader.vue';

function mountHeader() {
    return mount(TimesheetHeader, {
        props: { weekNumber: 12, rangeLabel: 'Mar 16 – Mar 22', weekTotalFormatted: '8h 00min' },
    });
}

describe('TimesheetHeader', () => {
    it('names the week arrows and keeps their test ids', async () => {
        const wrapper = mountHeader();
        const previous = wrapper.get('[data-testid="timesheet_prev_week"]');
        const next = wrapper.get('[data-testid="timesheet_next_week"]');
        expect(previous.element.tagName).toBe('BUTTON');
        expect(previous.attributes('aria-label')).toBe('Previous week');
        expect(next.attributes('aria-label')).toBe('Next week');

        await previous.trigger('click');
        await next.trigger('click');
        expect(wrapper.emitted('previous')).toHaveLength(1);
        expect(wrapper.emitted('next')).toHaveLength(1);
    });

    it('says the date label goes to this week', async () => {
        const wrapper = mountHeader();
        const current = wrapper.get('[data-testid="timesheet_week_display"]');
        expect(current.attributes('aria-label')).toContain('Go to this week');
        expect(current.text()).toContain('W12');
        await current.trigger('click');
        expect(wrapper.emitted('current')).toHaveLength(1);
    });
});
