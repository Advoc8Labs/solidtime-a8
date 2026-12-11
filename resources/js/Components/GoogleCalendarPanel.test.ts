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
        expect(wrapper.find('details').exists()).toBe(false);
    });
    it('does not create time entries while loading and emits only after Log time', async () => {
        const wrapper = render();
        await flushPromises();
        expect(wrapper.text()).toContain('Private meeting');
        expect(wrapper.emitted('select')).toBeUndefined();
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[event]]);
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Log time')!
            .trigger('click');
        expect(wrapper.emitted('select')?.[0]).toEqual([event]);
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
        expect(wrapper.text()).not.toContain('Private meeting');
        expect(wrapper.text()).toContain('Connect Google Calendar');
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[]]);
        wrapper.unmount();
    });
    it('disables importing events already logged', async () => {
        vi.mocked(axios.get).mockImplementation(async (url) => ({
            data: url.endsWith('/status')
                ? { connected: true }
                : url.endsWith('/calendars')
                  ? { calendars: [{ id: 'primary', name: 'Work' }] }
                  : { events: [{ ...event, imported: true }] },
        }));
        const wrapper = render();
        await flushPromises();
        expect(
            wrapper
                .findAll('button')
                .find((button) => button.text() === 'Logged')!
                .attributes('disabled')
        ).toBeDefined();
        expect(wrapper.emitted('events')?.at(-1)).toEqual([[]]);
        wrapper.unmount();
    });
});
