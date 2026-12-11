import { computed, ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import { useCalendarEvents } from './useCalendarEvents';
import type { CalendarPreview } from './calendarTypes';
import type { TimeEntry } from '@/packages/api/src';

dayjs.extend(utc);
vi.mock('../utils/time', () => ({
    getDayJsInstance: () => dayjs.utc,
    getLocalizedDayJs: (value?: string) => dayjs.utc(value),
}));
const preview = {
    key: 'google-1',
    title: 'Private meeting',
    start: '2026-12-07T09:00:00Z',
    end: '2026-12-07T10:00:00Z',
};
function setup(previews: CalendarPreview[] = [preview]) {
    const previewEvents = ref(previews);
    const timeEntries = ref([
        {
            id: 'logged',
            type: 'work',
            description: 'Logged work',
            start: preview.start,
            end: preview.end,
            project_id: null,
            task_id: null,
        } as TimeEntry,
    ]);
    const calendar = useCalendarEvents({
        timeEntries: () => timeEntries.value,
        previewEvents: () => previewEvents.value,
        projects: () => [],
        clients: () => [],
        tasks: () => [],
        calendarSettings: ref({ startHour: 0, endHour: 24, slotMinutes: 15, snapMinutes: 15 }),
        viewDays: computed(() => [dayjs.utc('2026-12-07'), dayjs.utc('2026-12-08')]),
        currentTime: ref(dayjs.utc('2026-12-07T12:00:00Z')),
        cssBackground: ref('#ffffff'),
        minutesToPixels: (minutes) => minutes,
        timeToMinutesFromMidnight: (time) => time.hour() * 60 + time.minute(),
    });
    return { ...calendar, previewEvents, timeEntries };
}
describe('private calendar previews', () => {
    it('lays previews beside logged entries without adding them to totals or editable events', () => {
        const calendar = setup();
        expect(calendar.dailyTotals.value['2026-12-07']).toBe(3600);
        expect(calendar.calendarEvents.value).toHaveLength(1);
        const real = calendar.eventsByDay.value['2026-12-07']![0]!;
        const ghost = calendar.previewsByDay.value['2026-12-07']![0]!;
        expect(ghost.top).toBe(540);
        expect(ghost.height).toBe(60);
        expect(ghost.width).toBe('50%');
        expect(real.width).toBe('50%');
        expect(ghost.left).not.toBe(real.left);
        expect('timeEntry' in ghost.event).toBe(false);
    });
    it('clips overnight previews and excludes the day at an exact midnight end', () => {
        const calendar = setup([
            { ...preview, start: '2026-12-07T23:00:00Z', end: '2026-12-08T01:00:00Z' },
        ]);
        expect(calendar.previewsByDay.value['2026-12-07']![0]!.height).toBe(60);
        expect(calendar.previewsByDay.value['2026-12-08']![0]!.height).toBe(60);
        calendar.previewEvents.value = [
            { ...preview, start: '2026-12-07T23:00:00Z', end: '2026-12-08T00:00:00Z' },
        ];
        expect(calendar.previewsByDay.value['2026-12-08']).toEqual([]);
    });
    it('removes previews immediately when cleared, restoring logged-entry width', () => {
        const calendar = setup();
        calendar.previewEvents.value = [];
        expect(calendar.previewsByDay.value['2026-12-07']).toEqual([]);
        expect(calendar.eventsByDay.value['2026-12-07']![0]!.width).toBe('100%');
        expect(calendar.dailyTotals.value['2026-12-07']).toBe(3600);
    });
});
