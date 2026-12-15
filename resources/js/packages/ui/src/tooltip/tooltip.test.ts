import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import IconButton from '../Buttons/IconButton.vue';
import InfoTip from './InfoTip.vue';
import Hint from './Hint.vue';

describe('IconButton', () => {
    it('uses the label as the accessible name and the shortcut as a key hint', () => {
        const wrapper = mount(IconButton, {
            props: { label: 'Search and commands', shortcut: 'Ctrl+K' },
            slots: { default: '<svg />' },
        });
        const button = wrapper.get('button');
        expect(button.attributes('aria-label')).toBe('Search and commands');
        expect(button.attributes('aria-keyshortcuts')).toBe('Ctrl+K');
        expect(button.attributes('type')).toBe('button');
    });

    it('wraps a disabled button in a focusable element so the reason can be read', () => {
        const wrapper = mount(IconButton, {
            props: { label: 'Delete', disabled: true, disabledReason: 'Has time entries' },
            slots: { default: '<svg />' },
        });
        expect(wrapper.get('button').attributes('disabled')).toBeDefined();
        expect(wrapper.find('span[tabindex="0"]').exists()).toBe(true);
    });

    it('passes listeners and attributes through to the button', async () => {
        let clicks = 0;
        const wrapper = mount(IconButton, {
            props: { label: 'Close' },
            attrs: { 'data-testid': 'close_button', onClick: () => clicks++ },
            slots: { default: '<svg />' },
        });
        const button = wrapper.get('button');
        expect(button.attributes('data-testid')).toBe('close_button');
        await button.trigger('click');
        expect(clicks).toBe(1);
    });
});

describe('InfoTip', () => {
    it('names the button after what it explains and describes it with the text', () => {
        const wrapper = mount(InfoTip, {
            props: { label: 'Team utilization', text: 'Billable hours ÷ available hours' },
        });
        const button = wrapper.get('[data-testid="info_tip"]');
        expect(button.attributes('aria-label')).toBe('About Team utilization');
        expect(button.attributes('aria-description')).toBe('Billable hours ÷ available hours');
    });
});

describe('Hint', () => {
    it('renders the trigger without an extra wrapper by default', () => {
        const wrapper = mount(Hint, {
            props: { text: 'Go to this week' },
            slots: { default: '<button>This week</button>' },
        });
        expect(wrapper.find('span[tabindex="0"]').exists()).toBe(false);
        expect(wrapper.get('button').text()).toBe('This week');
    });
});

describe('IconButton attributes', () => {
    it('puts click listeners and data attributes on the button', async () => {
        let clicks = 0;
        const wrapper = mount(IconButton, {
            props: { label: 'Open menu' },
            attrs: { onClick: () => clicks++, 'data-testid': 'open_menu' },
            slots: { default: '<svg />' },
        });
        await wrapper.get('button').trigger('click');
        expect(clicks).toBe(1);
        expect(wrapper.get('button').attributes('data-testid')).toBe('open_menu');
    });
});
