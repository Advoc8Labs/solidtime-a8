<script setup lang="ts">
// A8: suggestions panel of the calendar and timesheet, modeled on Productive's "My Time".
import { computed, ref } from 'vue';
import { CalendarDays, Pin, PinOff } from '@lucide/vue';
import type { GoogleCalendarEvent } from '@/Components/GoogleCalendarPanel.vue';
import type { Project, Task } from '@/packages/api/src';
import {
    type CalendarEventMatch,
    type PickedSuggestion,
    type TimeSuggestionItem,
    type TimeSuggestionLists,
} from '@/utils/timeSuggestions';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';

const props = defineProps<{
    lists?: TimeSuggestionLists;
    loading?: boolean;
    pinBusy?: boolean;
    // Unlogged Google Calendar events of the visible dates. Undefined hides the section.
    calendarEvents?: GoogleCalendarEvent[];
    calendarMatches?: Map<string, CalendarEventMatch>;
    projects: Project[];
    tasks: Task[];
    formatDuration: (seconds: number) => string;
}>();

const emit = defineEmits<{
    pick: [suggestion: PickedSuggestion];
    pickEvent: [event: GoogleCalendarEvent];
    pin: [item: TimeSuggestionItem];
    unpin: [pinId: string];
}>();

const sections = computed(() => [
    {
        id: 'pinned',
        title: 'Pinned',
        items: props.lists?.pinned ?? [],
        // A8: works on touch too, where nothing can be hovered
        empty: 'Use the pin icon on a suggestion to keep it here.',
    },
    {
        id: 'scheduled',
        // A8: the same name as in the project picker
        title: 'Scheduled this week',
        items: props.lists?.scheduled ?? [],
        empty: 'Nothing planned for you this week.',
    },
    {
        id: 'recent',
        title: 'Recent',
        items: props.lists?.recent ?? [],
        empty: 'No time tracked in the last 30 days.',
    },
]);

const sortedEvents = computed(() =>
    [...(props.calendarEvents ?? [])].sort((a, b) => a.start.localeCompare(b.start))
);

function matchLabel(event: GoogleCalendarEvent): string | undefined {
    const match = props.calendarMatches?.get(event.key);
    if (!match?.project_id) return undefined;
    const project = props.projects.find((item) => item.id === match.project_id);
    if (!project) return undefined;
    const task = match.task_id ? props.tasks.find((item) => item.id === match.task_id) : undefined;
    return task ? `${project.name} · ${task.name}` : project.name;
}

function eventTime(event: GoogleCalendarEvent): string {
    const start = getLocalizedDayJs(event.start);
    return `${start.format('ddd D')} · ${start.format('HH:mm')}–${getLocalizedDayJs(event.end).format('HH:mm')}`;
}

function detail(item: TimeSuggestionItem, section: string): string {
    const parts: string[] = [];
    if (item.client_name) parts.push(item.client_name);
    if (section === 'scheduled') {
        if (item.role_label) parts.push(item.role_label);
        if (item.planned_seconds)
            parts.push(`${props.formatDuration(item.planned_seconds)} planned`);
    }
    return parts.join(' · ') || 'No client';
}

const collapsed = ref<Record<string, boolean>>({});
</script>

<template>
    <aside
        aria-label="Time suggestions"
        data-testid="time_suggestions_panel"
        class="flex h-full flex-col overflow-y-auto text-sm">
        <section
            v-for="section in sections"
            :key="section.id"
            class="border-b border-default-background-separator px-3 py-2">
            <button
                type="button"
                class="flex w-full items-center justify-between py-1 text-xs font-semibold uppercase tracking-wide text-text-secondary"
                :aria-expanded="!collapsed[section.id]"
                @click="collapsed[section.id] = !collapsed[section.id]">
                <span>{{ section.title }}</span>
                <span class="font-normal">{{ section.items.length }}</span>
            </button>
            <template v-if="!collapsed[section.id]">
                <p v-if="loading && !lists" class="py-1 text-xs text-text-secondary">Loading…</p>
                <p v-else-if="section.items.length === 0" class="py-1 text-xs text-text-tertiary">
                    {{ section.empty }}
                </p>
                <ul v-else class="space-y-0.5" :data-testid="`time_suggestions_${section.id}`">
                    <li
                        v-for="item in section.items"
                        :key="`${section.id}-${item.project_id}-${item.task_id ?? ''}`"
                        class="group relative flex items-center rounded hover:bg-secondary">
                        <button
                            type="button"
                            class="flex min-w-0 flex-1 items-start gap-2 rounded px-2 py-1.5 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :title="`Track time to ${item.project_name}${item.task_name ? ' · ' + item.task_name : ''}`"
                            @click="
                                emit('pick', { projectId: item.project_id, taskId: item.task_id })
                            ">
                            <span
                                class="mt-1.5 h-2 w-2 shrink-0 rounded-full"
                                :style="{ backgroundColor: item.project_color }"
                                aria-hidden="true" />
                            <span class="min-w-0">
                                <span class="block truncate text-text-primary">
                                    {{ item.project_name
                                    }}<span v-if="item.task_name" class="text-text-secondary">
                                        · {{ item.task_name }}</span
                                    >
                                </span>
                                <span class="block truncate text-xs text-text-secondary">{{
                                    detail(item, section.id)
                                }}</span>
                            </span>
                        </button>
                        <button
                            v-if="item.pin_id"
                            type="button"
                            class="mr-1 rounded p-1 text-text-secondary hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :disabled="pinBusy"
                            :aria-label="`Unpin ${item.project_name}${item.task_name ? ' · ' + item.task_name : ''}`"
                            @click="emit('unpin', item.pin_id)">
                            <PinOff class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                        <button
                            v-else
                            type="button"
                            class="mr-1 rounded p-1 text-text-secondary opacity-0 hover:text-text-primary focus-visible:opacity-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring group-hover:opacity-100 group-focus-within:opacity-100 [@media(hover:none)]:opacity-100"
                            :disabled="pinBusy"
                            :aria-label="`Pin ${item.project_name}${item.task_name ? ' · ' + item.task_name : ''}`"
                            @click="emit('pin', item)">
                            <Pin class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </li>
                </ul>
            </template>
        </section>

        <section v-if="calendarEvents" class="px-3 py-2">
            <button
                type="button"
                class="flex w-full items-center justify-between py-1 text-xs font-semibold uppercase tracking-wide text-text-secondary"
                :aria-expanded="!collapsed.calendar"
                @click="collapsed.calendar = !collapsed.calendar">
                <span class="flex items-center gap-1"
                    ><CalendarDays class="h-3.5 w-3.5" aria-hidden="true" /> Calendar</span
                >
                <span class="font-normal">{{ sortedEvents.length }}</span>
            </button>
            <template v-if="!collapsed.calendar">
                <p v-if="sortedEvents.length === 0" class="py-1 text-xs text-text-tertiary">
                    No unlogged Google Calendar events in these dates.
                </p>
                <ul v-else class="space-y-0.5" data-testid="time_suggestions_calendar">
                    <li v-for="event in sortedEvents" :key="event.key">
                        <button
                            type="button"
                            class="w-full rounded px-2 py-1.5 text-left hover:bg-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            aria-description="Not logged: click to log time"
                            @click="emit('pickEvent', event)">
                            <span class="block truncate text-text-primary">{{ event.title }}</span>
                            <span class="block truncate text-xs text-text-secondary">{{
                                eventTime(event)
                            }}</span>
                            <span
                                v-if="matchLabel(event)"
                                class="block truncate text-xs text-text-secondary"
                                >→ {{ matchLabel(event) }}</span
                            >
                        </button>
                    </li>
                </ul>
            </template>
        </section>
    </aside>
</template>
