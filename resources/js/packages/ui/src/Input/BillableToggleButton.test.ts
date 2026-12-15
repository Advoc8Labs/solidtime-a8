import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BillableToggleButton from './BillableToggleButton.vue';

describe('BillableToggleButton', () => {
    it('keeps its label and stays clickable when the time does not count on Utilization', async () => {
        const wrapper = mount(BillableToggleButton, {
            props: {
                modelValue: false,
                notCountedReason: 'Time without a project counts as internal on Utilization.',
            },
        });
        const button = wrapper.get('button');

        expect(button.attributes('aria-label')).toBe('Billable');
        expect(button.attributes('aria-pressed')).toBe('false');
        expect(button.attributes('aria-description')).toBe(
            'Non-billable: click to make billable. Time without a project counts as internal on Utilization.'
        );
        expect(button.classes()).toContain('opacity-40');

        await button.trigger('click');
        expect(wrapper.emitted('changed')).toEqual([[true]]);
    });

    it('is not greyed out without a reason and says what a click does', () => {
        const wrapper = mount(BillableToggleButton, { props: { modelValue: true } });
        const button = wrapper.get('button');

        expect(button.attributes('aria-label')).toBe('Billable');
        expect(button.attributes('aria-pressed')).toBe('true');
        expect(button.attributes('aria-description')).toBe('Billable: click to make non-billable');
        expect(button.classes()).not.toContain('opacity-40');
    });
});
