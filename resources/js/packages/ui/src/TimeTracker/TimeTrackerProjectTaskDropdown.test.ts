/* eslint-disable vue/one-component-per-file */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, onMounted, ref } from 'vue';
import TimeTrackerProjectTaskDropdown from './TimeTrackerProjectTaskDropdown.vue';
import type { Client, Project, Task } from '@/packages/api/src';
import {
    projectShortcutsKey,
    type ProjectShortcutGroup,
    type ProjectShortcutsContext,
} from '@/packages/ui/src/Project/projectShortcuts';

const DropdownStub = defineComponent({
    props: {
        modelValue: {
            type: Boolean,
            default: false,
        },
    },
    emits: ['update:modelValue'],
    setup(_, { emit, slots }) {
        onMounted(() => emit('update:modelValue', true));
        return () => h('div', [slots.trigger?.(), slots.content?.()]);
    },
});

const FocusTrapStub = defineComponent({
    setup(_, { slots }) {
        return () => h('div', slots.default?.());
    },
});

function mountDropdown(
    props: Record<string, unknown> = {},
    shortcuts: ProjectShortcutsContext | null = null
) {
    return mount(TimeTrackerProjectTaskDropdown, {
        props: {
            project: null,
            task: null,
            projects: [] as Project[],
            tasks: [] as Task[],
            clients: [] as Client[],
            createProject: vi.fn(),
            createClient: vi.fn(),
            currency: 'EUR',
            enableEstimatedTime: false,
            organizationBillableRate: null,
            canCreateProject: false,
            ...props,
        },
        global: {
            stubs: {
                Dropdown: DropdownStub,
                UseFocusTrap: FocusTrapStub,
            },
            provide: shortcuts ? { [projectShortcutsKey as symbol]: shortcuts } : {},
        },
    });
}

async function openDropdown() {
    const wrapper = mountDropdown();
    await nextTick();
    await nextTick();
    return wrapper;
}

describe('TimeTrackerProjectTaskDropdown', () => {
    it('keeps the existing empty-string no-project value by default', async () => {
        const wrapper = await openDropdown();

        await wrapper.find('[data-project-id=""]').trigger('click');

        expect(wrapper.emitted('update:project')?.at(-1)).toEqual(['']);
        expect(wrapper.emitted('changed')?.at(-1)).toEqual(['', null]);
    });

    it('can emit null for no-project consumers that use null as the domain value', async () => {
        const wrapper = mountDropdown({ project: 'p-1', noProjectValue: null });
        await nextTick();
        await nextTick();

        await wrapper.find('[data-project-id=""]').trigger('click');

        expect(wrapper.emitted('update:project')?.at(-1)).toEqual([null]);
        expect(wrapper.emitted('changed')?.at(-1)).toEqual([null, null]);
    });

    it('still exposes "No Project" when projects are empty and project creation is allowed', async () => {
        const wrapper = mountDropdown({ canCreateProject: true });
        await nextTick();
        await nextTick();

        await wrapper.find('[data-project-id=""]').trigger('click');

        expect(wrapper.emitted('changed')?.at(-1)).toEqual(['', null]);
    });

    it("keeps a project's tasks visible when the search term matches the project name", async () => {
        const project = {
            id: 'p-dummy',
            name: 'dummy',
            color: '#fff',
            client_id: null,
            is_archived: false,
        } as unknown as Project;
        const tasks = [
            { id: 't-1', name: 'design', project_id: 'p-dummy', is_done: false },
            { id: 't-2', name: 'build', project_id: 'p-dummy', is_done: false },
        ] as unknown as Task[];

        const wrapper = mountDropdown({ projects: [project], tasks });
        await nextTick();
        await nextTick();

        const searchInput = wrapper.find('[data-testid="client_dropdown_search"]');
        await searchInput.setValue('dummy');
        await nextTick();

        // project itself shows up
        expect(wrapper.find('[data-project-id="p-dummy"]').exists()).toBe(true);
        // and its tasks are still available even though they don't match "dummy":
        // the task expander keeps showing all of the project's tasks
        expect(wrapper.text()).toContain('2 Tasks');
    });

    describe('project shortcuts', () => {
        const projects = [
            { id: 'p-a', name: 'Alpha', color: '#f00', client_id: null, is_archived: false },
            { id: 'p-b', name: 'Beta', color: '#0f0', client_id: null, is_archived: false },
            { id: 'p-old', name: 'Old', color: '#00f', client_id: null, is_archived: true },
        ] as unknown as Project[];

        function shortcutsContext(
            groups: ProjectShortcutGroup[],
            pinned: string[] = []
        ): ProjectShortcutsContext {
            return {
                groups: ref(groups),
                pinnedProjectIds: ref(pinned),
                togglePin: vi.fn(),
            };
        }

        it('renders exactly as before without shortcuts', async () => {
            const wrapper = mountDropdown({ projects });
            await nextTick();
            await nextTick();

            expect(wrapper.text()).not.toContain('Scheduled on this week');
            expect(wrapper.findAll('[data-project-id^="shortcut:"]')).toHaveLength(0);
            expect(wrapper.find('[data-testid="pin_project_button"]').exists()).toBe(false);
            expect(wrapper.find('[data-project-id="p-b"]').exists()).toBe(true);
        });

        it('lists the groups first in their order with hints, and keeps the normal list', async () => {
            const wrapper = mountDropdown(
                { projects },
                shortcutsContext([
                    {
                        id: 'scheduled',
                        name: 'Scheduled on this week',
                        items: [
                            { projectId: 'p-b', hint: '5h left' },
                            { projectId: 'p-old', hint: '1h left' },
                            { projectId: 'p-unknown', hint: '2h left' },
                        ],
                    },
                    { id: 'pinned', name: 'Pinned', items: [{ projectId: 'p-a' }] },
                    { id: 'recent', name: 'Recently tracked', items: [{ projectId: 'p-old' }] },
                ])
            );
            await nextTick();
            await nextTick();

            expect(wrapper.text()).toContain('Scheduled on this week');
            expect(wrapper.text()).toContain('Pinned');
            expect(wrapper.text()).toContain('5h left');
            // archived and unknown projects are left out, a group without projects is not shown
            expect(wrapper.text()).not.toContain('1h left');
            expect(wrapper.text()).not.toContain('2h left');
            expect(wrapper.text()).not.toContain('Recently tracked');
            const ids = wrapper
                .findAll('[data-project-id]')
                .map((row) => row.attributes('data-project-id'));
            expect(ids.slice(0, 2)).toEqual(['shortcut:scheduled:p-b', 'shortcut:pinned:p-a']);
            expect(ids).toContain('p-b');
            expect(ids).toContain('p-a');
        });

        it('selects the real project from a shortcut row', async () => {
            const wrapper = mountDropdown(
                { projects },
                shortcutsContext([{ id: 'pinned', name: 'Pinned', items: [{ projectId: 'p-b' }] }])
            );
            await nextTick();
            await nextTick();

            await wrapper.find('[data-project-id="shortcut:pinned:p-b"]').trigger('click');

            expect(wrapper.emitted('update:project')?.at(-1)).toEqual(['p-b']);
            expect(wrapper.emitted('changed')?.at(-1)).toEqual(['p-b', null]);
        });

        it('hides the groups while searching', async () => {
            const wrapper = mountDropdown(
                { projects },
                shortcutsContext([{ id: 'pinned', name: 'Pinned', items: [{ projectId: 'p-b' }] }])
            );
            await nextTick();
            await nextTick();

            await wrapper.find('[data-testid="client_dropdown_search"]').setValue('beta');
            await nextTick();

            expect(wrapper.findAll('[data-project-id^="shortcut:"]')).toHaveLength(0);
            expect(wrapper.find('[data-project-id="p-b"]').exists()).toBe(true);
        });

        it('pins the real project without selecting it, and shows pinned projects as pinned', async () => {
            const context = shortcutsContext(
                [{ id: 'pinned', name: 'Pinned', items: [{ projectId: 'p-b' }] }],
                ['p-b']
            );
            const wrapper = mountDropdown({ projects }, context);
            await nextTick();
            await nextTick();

            const pinnedRowButton = wrapper.find(
                '[data-project-id="shortcut:pinned:p-b"] [data-testid="pin_project_button"]'
            );
            expect(pinnedRowButton.attributes('aria-pressed')).toBe('true');
            expect(
                wrapper
                    .find('[data-project-id="p-b"] [data-testid="pin_project_button"]')
                    .attributes('aria-pressed')
            ).toBe('true');

            await wrapper
                .find('[data-project-id="p-a"] [data-testid="pin_project_button"]')
                .trigger('click');
            await pinnedRowButton.trigger('click');

            expect(context.togglePin).toHaveBeenNthCalledWith(1, 'p-a');
            expect(context.togglePin).toHaveBeenNthCalledWith(2, 'p-b');
            expect(wrapper.emitted('update:project')).toBeUndefined();
        });

        it('has no pin button on the No Project row', async () => {
            const wrapper = mountDropdown({ projects }, shortcutsContext([]));
            await nextTick();
            await nextTick();

            expect(
                wrapper.find('[data-project-id=""] [data-testid="pin_project_button"]').exists()
            ).toBe(false);
            expect(
                wrapper.find('[data-project-id="p-a"] [data-testid="pin_project_button"]').exists()
            ).toBe(true);
        });
    });
});
