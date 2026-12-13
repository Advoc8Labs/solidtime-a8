<script setup lang="ts">
// Logs a Google Calendar event as a time entry, with the matched project and task preselected (A8 time suggestions).
import axios from 'axios';
import { computed } from 'vue';
import TimeEntryCreateModal from '@/packages/ui/src/TimeEntry/TimeEntryCreateModal.vue';
import type { GoogleCalendarEvent } from '@/Components/GoogleCalendarPanel.vue';
import type {
    Client,
    CreateClientBody,
    CreateProjectBody,
    CreateTimeEntryBody,
    Project,
    Tag,
    Task,
} from '@/packages/api/src';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { type CalendarEventMatch, suggestionNoteFor } from '@/utils/timeSuggestions';

const show = defineModel<boolean>('show', { default: false });
const props = defineProps<{
    event?: GoogleCalendarEvent;
    match?: CalendarEventMatch;
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    tags: Tag[];
    enableEstimatedTime: boolean;
    currency: string;
    canCreateProject: boolean;
    organizationBillableRate: number | null;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createTag: (name: string) => Promise<Tag | undefined>;
}>();
const emit = defineEmits<{ imported: [event: GoogleCalendarEvent] }>();

const note = computed(() => suggestionNoteFor(props.match));

async function importEvent(entry: Omit<CreateTimeEntryBody, 'member_id'>): Promise<void> {
    const event = props.event;
    if (!event) return;
    // The server also teaches the matcher which project and task this event went to
    await axios.post(
        `/integrations/google-calendar/organizations/${getCurrentOrganizationId()}/import`,
        { ...entry, member_id: getCurrentMembershipId(), event_token: event.token }
    );
    emit('imported', event);
}
</script>

<template>
    <TimeEntryCreateModal
        v-model:show="show"
        :initial-description="event?.title"
        :start="event?.start"
        :end="event?.end"
        :initial-project-id="match?.project_id ?? null"
        :initial-task-id="match?.task_id ?? null"
        :suggestion-note="note"
        :projects="projects"
        :tasks="tasks"
        :clients="clients"
        :tags="tags"
        :enable-estimated-time="enableEstimatedTime"
        :currency="currency"
        :can-create-project="canCreateProject"
        :organization-billable-rate="organizationBillableRate"
        :create-time-entry="importEvent"
        :create-client="createClient"
        :create-project="createProject"
        :create-tag="createTag" />
</template>
