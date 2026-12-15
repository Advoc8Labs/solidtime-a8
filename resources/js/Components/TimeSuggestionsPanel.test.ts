import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import TimeSuggestionsPanel from './TimeSuggestionsPanel.vue';
import {
    suggestionNoteFor,
    withoutPinned,
    type TimeSuggestionItem,
    type TimeSuggestionLists,
} from '@/utils/timeSuggestions';
import type { Project, Task } from '@/packages/api/src';

vi.mock('@/packages/ui/src/utils/time', () => ({
    getLocalizedDayJs: (value: string) => ({ format: () => value }),
}));

function item(overrides: Partial<TimeSuggestionItem>): TimeSuggestionItem {
    return {
        project_id: 'p1',
        project_name: 'Website',
        project_color: '#ff0000',
        client_id: 'c1',
        client_name: 'Acme',
        task_id: null,
        task_name: null,
        pin_id: null,
        role_label: null,
        planned_seconds: null,
        last_tracked_at: null,
        ...overrides,
    };
}

const lists: TimeSuggestionLists = {
    week_start: '2026-12-14',
    pinned: [item({ task_id: 't1', task_name: 'Design', pin_id: 'pin1' })],
    scheduled: [
        item({
            project_id: 'p2',
            project_name: 'App',
            role_label: 'Designer',
            planned_seconds: 7200,
        }),
    ],
    recent: [item({ project_id: 'p3', project_name: 'Brand' })],
};

const event = {
    key: 'e1',
    title: 'Acme weekly',
    start: '2026-12-15T09:00:00Z',
    end: '2026-12-15T10:00:00Z',
    token: 'opaque',
    imported: false,
};

function render(props: Record<string, unknown> = {}) {
    return mount(TimeSuggestionsPanel, {
        props: {
            lists,
            projects: [{ id: 'p1', name: 'Website' }] as unknown as Project[],
            tasks: [{ id: 't1', name: 'Design', project_id: 'p1' }] as unknown as Task[],
            formatDuration: (seconds: number) => `${seconds / 3600}h`,
            ...props,
        },
    });
}

describe('time suggestions helpers', () => {
    it('never repeats a pinned combination under scheduled or recent', () => {
        const result = withoutPinned({
            ...lists,
            scheduled: [item({ task_id: 't1' }), item({ project_id: 'p2' })],
            recent: [item({ task_id: 't1' }), item({})],
        });
        expect(result.scheduled.map((i) => i.project_id)).toEqual(['p2']);
        // Same project without the task is a different combination
        expect(result.recent).toHaveLength(1);
        expect(result.recent[0]?.task_id).toBeNull();
    });

    it('explains why a project was preselected', () => {
        expect(suggestionNoteFor(undefined)).toBeUndefined();
        expect(
            suggestionNoteFor({
                key: 'e',
                project_id: 'p',
                task_id: null,
                matched_by: 'attendees',
                confidence: 0.75,
            })
        ).toContain('same attendees');
        expect(
            suggestionNoteFor({
                key: 'e',
                project_id: 'p',
                task_id: null,
                matched_by: 'title',
                confidence: 1,
            })
        ).toContain('similar title');
    });
});

describe('time suggestions panel', () => {
    it('shows each section with the client of the project', () => {
        const wrapper = render();
        expect(wrapper.get('[data-testid="time_suggestions_pinned"]').text()).toContain('Website');
        expect(wrapper.get('[data-testid="time_suggestions_pinned"]').text()).toContain('Design');
        expect(wrapper.get('[data-testid="time_suggestions_pinned"]').text()).toContain('Acme');
        expect(wrapper.get('[data-testid="time_suggestions_scheduled"]').text()).toContain(
            'Designer'
        );
        expect(wrapper.get('[data-testid="time_suggestions_scheduled"]').text()).toContain(
            '2h planned'
        );
        expect(wrapper.get('[data-testid="time_suggestions_recent"]').text()).toContain('Brand');
    });

    it('picks project and task together', async () => {
        const wrapper = render();
        await wrapper.get('[title="Track time to Website · Design"]').trigger('click');
        expect(wrapper.emitted('pick')).toEqual([[{ projectId: 'p1', taskId: 't1' }]]);
    });

    it('says how to pin when nothing is pinned, and names the scheduled section', () => {
        const wrapper = render({ lists: { ...lists, pinned: [] } });
        expect(wrapper.text()).toContain('Use the pin icon on a suggestion to keep it here.');
        expect(wrapper.text()).toContain('Scheduled this week');
    });

    it('pins and unpins', async () => {
        const wrapper = render();
        await wrapper.get('[aria-label="Pin App"]').trigger('click');
        expect(wrapper.emitted('pin')?.[0]?.[0]).toMatchObject({ project_id: 'p2' });
        await wrapper.get('[aria-label="Unpin Website · Design"]').trigger('click');
        expect(wrapper.emitted('unpin')).toEqual([['pin1']]);
    });

    it('lists calendar events with their matched project, unaffected by pins', async () => {
        const wrapper = render({
            calendarEvents: [event],
            calendarMatches: new Map([
                [
                    'e1',
                    {
                        key: 'e1',
                        project_id: 'p1',
                        task_id: 't1',
                        matched_by: 'title',
                        confidence: 1,
                    },
                ],
            ]),
        });
        const calendar = wrapper.get('[data-testid="time_suggestions_calendar"]');
        expect(calendar.text()).toContain('Acme weekly');
        expect(calendar.text()).toContain('→ Website · Design');
        await calendar.get('button').trigger('click');
        expect(wrapper.emitted('pickEvent')).toEqual([[event]]);
    });

    it('hides the calendar section without calendar events', () => {
        expect(render().find('[data-testid="time_suggestions_calendar"]').exists()).toBe(false);
    });
});
