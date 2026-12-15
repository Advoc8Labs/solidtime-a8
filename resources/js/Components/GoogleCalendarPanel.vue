<script setup lang="ts">
import axios from 'axios';
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import Popover from '@/packages/ui/src/popover/Popover.vue';
import PopoverContent from '@/packages/ui/src/popover/PopoverContent.vue';
import PopoverTrigger from '@/packages/ui/src/popover/PopoverTrigger.vue';
import { CalendarDays, Check, ChevronDown, LockKeyhole, RefreshCw, Search } from '@lucide/vue';
import { Button } from '@/packages/ui/src/Buttons';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import ConfirmActionDialog from '@/packages/ui/src/TimeEntry/ConfirmActionDialog.vue';

import type { GoogleCalendarEvent } from '@/utils/timeSuggestions';
export type { GoogleCalendarEvent };
const props = defineProps<{ start?: string; end?: string; refreshKey: number }>();
const emit = defineEmits<{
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
const showEvents = ref(true);
const pickerOpen = ref(false);
const search = ref('');
const selectedName = computed(
    () =>
        calendars.value.find((calendar) => calendar.id === selected.value)?.name ??
        'Choose calendar'
);
const filteredCalendars = computed(() =>
    calendars.value.filter((calendar) =>
        calendar.name.toLowerCase().includes(search.value.trim().toLowerCase())
    )
);
const unloggedCount = computed(() => events.value.filter((event) => !event.imported).length);
watch(pickerOpen, () => {
    search.value = '';
});
function chooseCalendar(id: string) {
    selected.value = id;
    pickerOpen.value = false;
}

watch(
    [events, showEvents],
    ([value, visible]) => emit('events', visible ? value.filter((event) => !event.imported) : []),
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
// A8: disconnecting signs the user out of Google here, so it asks first
const showDisconnectConfirm = ref(false);
function requestDisconnect() {
    pickerOpen.value = false;
    showDisconnectConfirm.value = true;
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
    <section
        v-if="available"
        aria-label="Google Calendar"
        class="shrink-0 border-b border-default-background-separator px-4 py-2">
        <div class="flex flex-wrap items-center gap-2">
            <CalendarDays class="h-4 w-4 shrink-0 text-text-secondary" aria-hidden="true" />
            <span class="text-sm font-medium">Google Calendar</span>
            <template v-if="connected">
                <Popover v-model:open="pickerOpen">
                    <PopoverTrigger as-child>
                        <Button
                            variant="outline"
                            size="sm"
                            class="max-w-[min(20rem,65vw)]"
                            aria-label="Choose Google calendar">
                            <span class="truncate">{{ selectedName }}</span>
                            <ChevronDown class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        </Button>
                    </PopoverTrigger>
                    <PopoverContent align="start" class="w-80 max-w-[calc(100vw-2rem)] p-0">
                        <div
                            class="flex items-center gap-2 border-b border-default-background-separator p-3">
                            <Search
                                class="h-4 w-4 shrink-0 text-text-secondary"
                                aria-hidden="true" />
                            <input
                                v-model="search"
                                type="search"
                                aria-label="Search calendars"
                                placeholder="Search calendars…"
                                class="min-w-0 w-full border-0 bg-transparent p-0 text-sm focus:ring-0" />
                        </div>
                        <div aria-label="Calendars" class="max-h-60 overflow-y-auto p-1">
                            <button
                                v-for="calendar in filteredCalendars"
                                :key="calendar.id"
                                type="button"
                                :aria-pressed="selected === calendar.id"
                                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm hover:bg-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                @click="chooseCalendar(calendar.id)">
                                <Check
                                    class="h-4 w-4 shrink-0"
                                    :class="selected === calendar.id ? 'opacity-100' : 'opacity-0'"
                                    aria-hidden="true" />
                                <span class="min-w-0 break-words">{{ calendar.name }}</span>
                                <span
                                    v-if="calendar.primary"
                                    class="ml-auto text-xs text-text-secondary"
                                    >Primary</span
                                >
                            </button>
                            <p
                                v-if="!filteredCalendars.length"
                                class="px-3 py-4 text-sm text-text-secondary">
                                No calendars found.
                            </p>
                        </div>
                        <div class="space-y-3 border-t border-default-background-separator p-3">
                            <p class="text-xs leading-relaxed text-text-secondary">
                                Only you see these events. Logging time shares the saved entry with
                                your team under its normal permissions. Notes and attendees stay
                                private.
                            </p>
                            <div class="flex items-center justify-between gap-3 text-xs">
                                <a :href="`${base}/connect`" class="underline underline-offset-2"
                                    >Reconnect account</a
                                >
                                <button
                                    type="button"
                                    class="text-red-500 hover:underline"
                                    @click="requestDisconnect">
                                    Disconnect
                                </button>
                            </div>
                        </div>
                    </PopoverContent>
                </Popover>
                <Hint text="Refresh events" :focusable="loading">
                    <Button
                        variant="ghost"
                        size="sm"
                        aria-label="Refresh events"
                        :disabled="loading"
                        @click="loadEvents">
                        <RefreshCw
                            class="h-4 w-4"
                            :class="{ 'animate-spin': loading }"
                            aria-hidden="true" />
                    </Button>
                </Hint>
                <label class="flex cursor-pointer items-center gap-2 text-xs">
                    <input
                        v-model="showEvents"
                        type="checkbox"
                        class="rounded border-input text-primary focus:ring-ring" />
                    Show events
                </label>
                <span role="status" class="text-xs text-text-secondary">
                    {{
                        loading
                            ? 'Loading…'
                            : !showEvents
                              ? 'Events hidden'
                              : `${unloggedCount} not logged`
                    }}
                </span>
            </template>
            <a
                v-else
                :href="`${base}/connect`"
                aria-describedby="google-calendar-connection-help"
                class="rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground"
                >Connect Google Calendar</a
            >
            <span class="ml-auto flex items-center gap-1 text-xs text-text-secondary">
                <LockKeyhole class="h-3 w-3" aria-hidden="true" /> Private to you
            </span>
        </div>
        <p
            v-if="!connected"
            id="google-calendar-connection-help"
            class="mt-2 max-w-2xl text-xs leading-relaxed text-text-secondary">
            Connect your own work Google account and allow read-only access to your calendars and
            events. Each person connects separately. Your events stay private to you until you log
            them as time entries, when your team’s normal visibility rules apply.
        </p>
        <p v-if="error" role="alert" class="mt-2 text-sm text-red-500">
            {{ error }} <button class="underline" @click="initialize">Try again</button>
        </p>
        <p
            v-else-if="connected && !loading && showEvents && events.length === 0"
            class="mt-2 text-xs text-text-secondary">
            No timed events in these dates. All-day, cancelled and declined events are excluded.
        </p>
        <ConfirmActionDialog
            v-model:open="showDisconnectConfirm"
            title="Disconnect Google Calendar?"
            description="You'll need to sign in again."
            confirm-label="Disconnect"
            @confirm="disconnect" />
    </section>
</template>
