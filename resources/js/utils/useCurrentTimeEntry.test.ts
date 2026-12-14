import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import { describe, expect, it } from 'vitest';
import type { TimeEntry } from '@/packages/api/src';
import { AxiosError, AxiosHeaders } from 'axios';
import {
    getLastWorkTimeEntry,
    isTimeEntryStillRunningError,
    mergeDraftIntoRunningEntry,
} from './useCurrentTimeEntry';

dayjs.extend(utc);

function timeEntry(id: string, start: string, type: 'work' | 'break'): TimeEntry {
    return {
        id,
        start,
        end: null,
        duration: null,
        description: '',
        project_id: null,
        task_id: null,
        organization_id: 'organization-1',
        user_id: 'user-1',
        tags: [],
        billable: false,
        type,
    } as TimeEntry;
}

describe('getLastWorkTimeEntry', () => {
    it('returns the newest work entry that is not in the future', () => {
        const entries = [
            timeEntry('future-work', '2026-07-14T14:00:00Z', 'work'),
            timeEntry('break', '2026-07-14T12:00:00Z', 'break'),
            timeEntry('last-work', '2026-07-14T11:00:00Z', 'work'),
            timeEntry('older-work', '2026-07-14T10:00:00Z', 'work'),
        ];

        expect(getLastWorkTimeEntry(entries, dayjs.utc('2026-07-14T13:00:00Z'))?.id).toBe(
            'last-work'
        );
    });
});

describe('mergeDraftIntoRunningEntry', () => {
    it('fills the blank fields of the running timer with what was typed', () => {
        const running = timeEntry('running', '2026-07-14T10:00:00Z', 'work');
        const draft = {
            ...timeEntry('', '', 'work'),
            description: 'Client call',
            project_id: 'project-1',
            task_id: 'task-1',
            billable: true,
            tags: ['tag-1'],
        };

        const { entry, changed } = mergeDraftIntoRunningEntry(running, draft);

        expect(changed).toBe(true);
        expect(entry).toMatchObject({
            id: 'running',
            start: '2026-07-14T10:00:00Z',
            description: 'Client call',
            project_id: 'project-1',
            task_id: 'task-1',
            billable: true,
            tags: ['tag-1'],
        });
    });

    it('keeps what the running timer already has', () => {
        const running = {
            ...timeEntry('running', '2026-07-14T10:00:00Z', 'work'),
            description: 'Started on phone',
            project_id: 'project-2',
        };
        const draft = {
            ...timeEntry('', '', 'work'),
            description: 'Typed on desktop',
            project_id: 'project-1',
        };

        const { entry, changed } = mergeDraftIntoRunningEntry(running, draft);

        expect(changed).toBe(false);
        expect(entry.description).toBe('Started on phone');
        expect(entry.project_id).toBe('project-2');
    });

    it('does not merge into a running break', () => {
        const running = timeEntry('break', '2026-07-14T10:00:00Z', 'break');
        const draft = { ...timeEntry('', '', 'work'), description: 'Client call' };

        expect(mergeDraftIntoRunningEntry(running, draft)).toEqual({
            entry: running,
            changed: false,
        });
    });
});

describe('isTimeEntryStillRunningError', () => {
    function apiError(key: string): AxiosError {
        return new AxiosError('Request failed', '400', undefined, undefined, {
            status: 400,
            statusText: 'Bad Request',
            headers: {},
            config: { headers: new AxiosHeaders() },
            data: { key, message: 'Time entry is still running' },
        });
    }

    it('recognizes the server key', () => {
        expect(isTimeEntryStillRunningError(apiError('time_entry_still_running'))).toBe(true);
    });

    it('ignores other errors', () => {
        expect(isTimeEntryStillRunningError(apiError('overlapping_time_entry'))).toBe(false);
        expect(isTimeEntryStillRunningError(new Error('boom'))).toBe(false);
    });
});
