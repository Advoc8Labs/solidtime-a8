import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import GoogleCalendarPanel from './GoogleCalendarPanel.vue';
import axios from 'axios';

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        delete: vi.fn(),
        isAxiosError: (error: unknown) => Boolean((error as { response?: unknown })?.response),
        isCancel: () => false,
    },
}));
vi.mock('@/packages/ui/src/utils/time', () => ({
    getLocalizedDayJs: (value: string) => ({ format: () => value }),
}));
vi.mock('@/packages/ui/src/Buttons', () => ({ Button: { template: '<button><slot /></button>' } }));
const event = {
    key: 'one',
    title: 'Private meeting',
    start: '2026-12-02T16:00:00Z',
    end: '2026-12-02T17:00:00Z',
    token: 'opaque',
    imported: false,
};
function render() {
    return mount(GoogleCalendarPanel, {
        global: {
            stubs: {
                Popover: { template: '<div><slot /></div>' },
                PopoverTrigger: { template: '<div><slot /></div>' },
                PopoverContent: { template: '<div><slot /></div>' },
                Hint: { template: '<div><slot /></div>' },
                ConfirmActionDialog: {
                    props: ['open', 'title', 'description', 'confirmLabel'],
                    emits: ['confirm', 'update:open'],
                    template:
                        '<div v-if="open" data-testid="confirm"><p>{{ title }} {{ description }}</p><button @click="$emit(\'confirm\')">Yes, disconnect</button></div>',
                },
            },
        },
        props: { start: '2026-12-01T00:00:00Z', end: '2026-12-08T00:00:00Z', refreshKey: 0 },
    });
}
beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(axios.get).mockImplementation(async (url) => ({
        data: url.endsWith('/status')
            ? { connected: true }
            : url.endsWith('/calendars')
              ? { calendars: [{ id: 'primary', name: 'Work', primary: true }] }
              : { events: [event] },
    }));
    vi.mocked(axios.delete).mockResolvedValue({ data: { connected: false } });
});
describe('private Google calendar panel', () => {
    it('hides when disabled or impersonating', async () => {
        vi.mocked(axios.get).mockRejectedValue({ response: { status: 403 } });
        const wrapper = render();
        await flushPromises();
        expect(wrapper.find('section').exists()).toBe(false);
    });
    it('shows a compact summary and hides previews without disconnecting', async () => {
        const wrapper = render();
        await flushPromises();
        expect(wrapper.text()).toContain('1 not logged');
        expect(wrapper.text()).not.toContain('Private meeting');
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[event]]);
        await wrapper.find('input[type="checkbox"]').setValue(false);
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[]]);
        expect(wrapper.text()).toContain('Events hidden');
        expect(axios.delete).not.toHaveBeenCalled();
        await wrapper.find('input[type="checkbox"]').setValue(true);
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[event]]);
        wrapper.unmount();
    });
    it('clears private events after disconnecting', async () => {
        const wrapper = render();
        await flushPromises();
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Disconnect')!
            .trigger('click');
        await flushPromises();
        // A8: nothing happens until the user confirms
        expect(axios.delete).not.toHaveBeenCalled();
        expect(wrapper.get('[data-testid="confirm"]').text()).toContain(
            "Disconnect Google Calendar? You'll need to sign in again."
        );
        await wrapper.get('[data-testid="confirm"] button').trigger('click');
        await flushPromises();
        expect(axios.delete).toHaveBeenCalledOnce();
        expect(wrapper.text()).not.toContain('Private meeting');
        expect(wrapper.text()).toContain('Connect Google Calendar');
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[]]);
        wrapper.unmount();
    });
    it('excludes already logged events from the preview count', async () => {
        vi.mocked(axios.get).mockImplementation(async (url) => ({
            data: url.endsWith('/status')
                ? { connected: true }
                : url.endsWith('/calendars')
                  ? { calendars: [{ id: 'primary', name: 'Work' }] }
                  : { events: [{ ...event, imported: true }] },
        }));
        const wrapper = render();
        await flushPromises();
        expect(wrapper.text()).toContain('0 not logged');
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[]]);
        wrapper.unmount();
    });
    it('filters calendar choices and loads the chosen calendar', async () => {
        vi.mocked(axios.get).mockImplementation(async (url) => ({
            data: url.endsWith('/status')
                ? { connected: true }
                : url.endsWith('/calendars')
                  ? {
                        calendars: [
                            { id: 'primary', name: 'Work', primary: true },
                            { id: 'team', name: 'Team calendar', primary: false },
                        ],
                    }
                  : { events: [event] },
        }));
        const wrapper = render();
        await flushPromises();
        await wrapper.find('input[type="search"]').setValue('team');
        expect(wrapper.findAll('button[aria-pressed]')).toHaveLength(1);
        await wrapper.find('button[aria-pressed]').trigger('click');
        await flushPromises();
        expect(axios.get).toHaveBeenLastCalledWith(
            '/integrations/google-calendar/events',
            expect.objectContaining({ params: expect.objectContaining({ calendar_id: 'team' }) })
        );
        wrapper.unmount();
    });
});
