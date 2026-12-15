import { beforeEach, describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import TimesheetCell from './TimesheetCell.vue';
import { formatHumanReadableDuration } from '@/packages/ui/src/utils/time';
import type { TimesheetCell as TimesheetCellType } from '@/utils/useTimesheetGrid';

function buildCell(totalSeconds: number): TimesheetCellType {
    return {
        dayIndex: 0,
        date: '2026-04-13',
        entries: [],
        totalSeconds,
    };
}

function mountTimesheetCell(totalSeconds = 2 * 3600) {
    return mount(TimesheetCell, {
        props: {
            cell: buildCell(totalSeconds),
            dayIndex: 0,
            date: '2026-04-13',
            isToday: false,
            hasRunningEntry: false,
        },
    });
}

describe('TimesheetCell', () => {
    it('emits 0 when the cleared value is committed on blur', async () => {
        const wrapper = mountTimesheetCell();
        const input = wrapper.get('input');

        await input.trigger('focus');
        await input.setValue('');
        await input.trigger('blur');

        expect(wrapper.emitted('update')).toEqual([[0]]);
    });

    it('emits 0 when the cleared value is committed with Enter', async () => {
        const wrapper = mountTimesheetCell();
        const input = wrapper.get('input');

        await input.trigger('focus');
        await input.setValue('');
        await input.trigger('keydown', { key: 'Enter' });

        expect(wrapper.emitted('update')).toEqual([[0]]);
    });

    it('restores the previous value and emits nothing on Escape', async () => {
        const wrapper = mountTimesheetCell();
        const input = wrapper.get('input');
        const previousValue = formatHumanReadableDuration(2 * 3600, 'hours-minutes', 'point');

        await input.trigger('focus');
        await input.setValue('');
        await input.trigger('keydown', { key: 'Escape' });
        await nextTick();

        expect(wrapper.emitted('update')).toBeUndefined();
        expect((input.element as HTMLInputElement).value).toBe(previousValue);
    });

    it('shows a pending 0 (delete in flight) over the cell total', () => {
        const wrapper = mount(TimesheetCell, {
            props: {
                cell: buildCell(2 * 3600),
                dayIndex: 0,
                date: '2026-04-13',
                isToday: false,
                hasRunningEntry: false,
                pendingSeconds: 0,
            },
        });

        // `??` (not `||`): a pending 0 must win over the 2h cell total.
        expect((wrapper.get('input').element as HTMLInputElement).value).toBe('');
    });

    it('disables editing while the cell is saving', () => {
        const wrapper = mount(TimesheetCell, {
            props: {
                cell: buildCell(2 * 3600),
                dayIndex: 0,
                date: '2026-04-13',
                isToday: false,
                hasRunningEntry: false,
                saveStatus: 'saving',
            },
        });

        expect((wrapper.get('input').element as HTMLInputElement).disabled).toBe(true);
    });

    it('renders read-only and emits nothing when the row is read-only', async () => {
        const wrapper = mount(TimesheetCell, {
            props: {
                cell: buildCell(2 * 3600),
                dayIndex: 0,
                date: '2026-04-13',
                isToday: false,
                hasRunningEntry: false,
                readonly: true,
            },
        });

        const input = wrapper.get('input');
        expect((input.element as HTMLInputElement).disabled).toBe(true);

        await input.trigger('focus');
        await input.setValue('4h');
        await input.trigger('blur');

        expect(wrapper.emitted('update')).toBeUndefined();
    });

    describe('A8: names and hints', () => {
        beforeEach(() => window.sessionStorage.clear());

        it('names the input after the row and day', () => {
            const wrapper = mount(TimesheetCell, {
                props: {
                    cell: buildCell(0),
                    dayIndex: 0,
                    date: '2026-04-13',
                    isToday: false,
                    hasRunningEntry: false,
                    rowLabel: 'Website',
                },
            });
            expect(wrapper.get('input').attributes('aria-label')).toBe(
                'Hours for Website on Mon 13'
            );
        });

        it('explains how typing works on the first focus of the session only', async () => {
            const first = mountTimesheetCell(0);
            await first.get('input').trigger('focus');
            await nextTick();
            expect(document.body.textContent).toContain('New time starts at 9:00');
            await first.get('input').trigger('blur');
            first.unmount();

            const second = mountTimesheetCell(0);
            await second.get('input').trigger('focus');
            await nextTick();
            expect(document.body.textContent).not.toContain('New time starts at 9:00');
            second.unmount();
        });

        it('makes a locked cell focusable so its reason can be read', () => {
            const wrapper = mount(TimesheetCell, {
                props: {
                    cell: buildCell(3600),
                    dayIndex: 0,
                    date: '2026-04-13',
                    isToday: false,
                    hasRunningEntry: false,
                    readonly: true,
                    readonlyReason: 'This day is submitted.',
                },
            });
            const wrapperSpan = wrapper.get('[data-testid="timesheet_cell_readonly"]');
            expect(wrapperSpan.attributes('tabindex')).toBe('0');
        });
    });
});
