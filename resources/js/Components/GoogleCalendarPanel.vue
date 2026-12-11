<script setup lang="ts">
import axios from 'axios';
import { onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { Button } from '@/packages/ui/src/Buttons';

export interface GoogleCalendarEvent {
    key: string;
    title: string;
    start: string;
    end: string;
    token: string;
    imported: boolean;
}
const props = defineProps<{ start?: string; end?: string; refreshKey: number }>();
const emit = defineEmits<{
    select: [event: GoogleCalendarEvent];
    events: [events: GoogleCalendarEvent[]];
}>();
const base = '/integrations/google-calendar';
const available = ref(false);
const connected = ref(false);
const loading = ref(false);
const error = ref('');
const calendars = ref<{ id: string; name: string; primary: boolean }[]>([]);
const selected = ref('');
const events = ref<GoogleCalendarEvent[]>([]);
watch(
    events,
    (value) =>
        emit(
            'events',
            value.filter((event) => !event.imported)
        ),
    { immediate: true, flush: 'sync' }
);
let request: AbortController | undefined;
let generation = 0;

function message(cause: unknown): string {
    if (axios.isAxiosError(cause)) {
        return (
            Object.values(cause.response?.data?.errors ?? {})
                .flat()
                .join(' ') ||
            cause.response?.data?.message ||
            'Could not load Google Calendar. Please try again.'
        );
    }
    return 'Could not load Google Calendar. Please try again.';
}
async function loadEvents() {
    request?.abort();
    const current = ++generation;
    events.value = [];
    if (!connected.value || !selected.value || !props.start || !props.end) return;
    request = new AbortController();
    loading.value = true;
    error.value = '';
    try {
        const { data } = await axios.get(`${base}/events`, {
            params: { calendar_id: selected.value, start: props.start, end: props.end },
            signal: request.signal,
        });
        if (current === generation) events.value = data.events;
    } catch (cause) {
        if (current === generation && !axios.isCancel(cause)) error.value = message(cause);
    } finally {
        if (current === generation) loading.value = false;
    }
}
async function initialize() {
    error.value = '';
    try {
        const { data } = await axios.get(`${base}/status`);
        available.value = true;
        connected.value = data.connected;
        if (connected.value) {
            const response = await axios.get(`${base}/calendars`);
            calendars.value = response.data.calendars;
            const nextCalendar =
                calendars.value.find((calendar) => calendar.primary)?.id ??
                calendars.value[0]?.id ??
                '';
            if (selected.value === nextCalendar) await loadEvents();
            else selected.value = nextCalendar;
        }
    } catch (cause) {
        if (axios.isAxiosError(cause) && [403, 404].includes(cause.response?.status ?? 0)) return;
        available.value = true;
        error.value = message(cause);
    }
    const result = new URLSearchParams(window.location.search).get('google_calendar');
    if (result === 'failed' || result === 'cancelled') {
        error.value =
            result === 'cancelled'
                ? 'Google Calendar connection was cancelled.'
                : 'Connection failed. Please reconnect and allow both calendar permissions.';
        const url = new URL(window.location.href);
        url.searchParams.delete('google_calendar');
        window.history.replaceState({}, '', url);
    }
}
async function disconnect() {
    try {
        await axios.delete(`${base}/connection`);
        request?.abort();
        ++generation;
        events.value = [];
        calendars.value = [];
        selected.value = '';
        connected.value = false;
        loading.value = false;
        error.value = '';
    } catch (cause) {
        error.value = message(cause);
    }
}
watch(() => [props.start, props.end, props.refreshKey, selected.value], loadEvents);
onMounted(initialize);
onBeforeUnmount(() => {
    request?.abort();
    ++generation;
    emit('events', []);
});
</script>

<template>
    <details
        v-if="available"
        class="shrink-0 border-b border-default-background-separator px-4 py-3">
        <summary class="cursor-pointer font-medium">Google Calendar · Private to you</summary>
        <div class="pt-3 space-y-3">
            <p class="text-sm text-text-secondary">
                Only you can see these events. When you log time, the saved description, times and
                project follow your team’s normal time-entry permissions. Event notes and attendees
                are never copied.
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <template v-if="connected">
                    <label for="google-calendar-choice" class="text-sm">Calendar</label>
                    <select
                        id="google-calendar-choice"
                        v-model="selected"
                        class="rounded-md bg-default-background border-default-background-separator text-sm max-w-xs">
                        <option
                            v-for="calendar in calendars"
                            :key="calendar.id"
                            :value="calendar.id">
                            {{ calendar.name }}
                        </option>
                    </select>
                    <Button variant="secondary" :disabled="loading" @click="loadEvents"
                        >Refresh</Button
                    >
                    <Button variant="secondary" @click="disconnect">Disconnect</Button>
                </template>
                <a :href="`${base}/connect`" class="text-sm underline">{{
                    connected ? 'Reconnect Google account' : 'Connect Google Calendar'
                }}</a>
            </div>
            <p v-if="error" role="alert" class="text-sm text-red-500">
                {{ error }} <button class="underline" @click="initialize">Try again</button>
            </p>
            <p v-if="loading" role="status" class="text-sm">Loading your events…</p>
            <p v-else-if="connected && !error && events.length === 0" class="text-sm">
                No timed events in the visible calendar dates. All-day, cancelled and declined
                events are excluded.
            </p>
            <ul class="max-h-56 overflow-y-auto divide-y divide-default-background-separator">
                <li
                    v-for="event in events"
                    :key="event.key"
                    class="flex items-center justify-between gap-4 py-2">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-medium">{{ event.title }}</p>
                        <p class="text-xs text-text-secondary">
                            {{ getLocalizedDayJs(event.start).format('ddd, MMM D · HH:mm') }} –
                            {{ getLocalizedDayJs(event.end).format('ddd, MMM D · HH:mm') }}
                        </p>
                    </div>
                    <Button
                        variant="secondary"
                        :disabled="event.imported"
                        @click="emit('select', event)"
                        >{{ event.imported ? 'Logged' : 'Log time' }}</Button
                    >
                </li>
            </ul>
        </div>
    </details>
</template>
