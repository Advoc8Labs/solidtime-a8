/* eslint-disable vue/one-component-per-file */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, onMounted } from 'vue';
import TimeTrackerProjectTaskDropdown from './TimeTrackerProjectTaskDropdown.vue';
import type { Client, Project, Task } from '@/packages/api/src';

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

function mountDropdown(props: Record<string, unknown> = {}) {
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

    describe('planned projects', () => {
        const projects = [
            { id: 'p-a', name: 'Alpha', color: '#f00', client_id: null, is_archived: false },
            { id: 'p-b', name: 'Beta', color: '#0f0', client_id: null, is_archived: false },
            { id: 'p-old', name: 'Old', color: '#00f', client_id: null, is_archived: true },
        ] as unknown as Project[];

        it('renders exactly as before without planned projects', async () => {
            const wrapper = mountDropdown({ projects });
            await nextTick();
            await nextTick();

            expect(wrapper.text()).not.toContain('Planned for you this week');
            expect(wrapper.findAll('[data-project-id^="planned:"]')).toHaveLength(0);
            expect(wrapper.find('[data-project-id="p-b"]').exists()).toBe(true);
        });

        it('lists planned projects first with their hint, and keeps the normal list', async () => {
            const wrapper = mountDropdown({
                projects,
                plannedProjects: [
                    { projectId: 'p-b', hint: '5h left' },
                    { projectId: 'p-old', hint: '1h left' },
                    { projectId: 'p-unknown', hint: '2h left' },
                ],
            });
            await nextTick();
            await nextTick();

            expect(wrapper.text()).toContain('Planned for you this week');
            expect(wrapper.text()).toContain('5h left');
            // archived and unknown projects are left out of the group
            expect(wrapper.text()).not.toContain('1h left');
            expect(wrapper.text()).not.toContain('2h left');
            const ids = wrapper
                .findAll('[data-project-id]')
                .map((row) => row.attributes('data-project-id'));
            expect(ids[0]).toBe('planned:p-b');
            expect(ids).toContain('p-b');
            expect(ids).toContain('p-a');
        });

        it('selects the real project from a planned row', async () => {
            const wrapper = mountDropdown({
                projects,
                plannedProjects: [{ projectId: 'p-b', hint: '5h left' }],
            });
            await nextTick();
            await nextTick();

            await wrapper.find('[data-project-id="planned:p-b"]').trigger('click');

            expect(wrapper.emitted('update:project')?.at(-1)).toEqual(['p-b']);
            expect(wrapper.emitted('changed')?.at(-1)).toEqual(['p-b', null]);
        });

        it('hides the planned group while searching', async () => {
            const wrapper = mountDropdown({
                projects,
                plannedProjects: [{ projectId: 'p-b', hint: '5h left' }],
            });
            await nextTick();
            await nextTick();

            await wrapper.find('[data-testid="client_dropdown_search"]').setValue('beta');
            await nextTick();

            expect(wrapper.text()).not.toContain('Planned for you this week');
            expect(wrapper.find('[data-project-id="p-b"]').exists()).toBe(true);
        });
    });
});
