import { describe, expect, it } from 'vitest';
import { timesheetGridLayout } from './gridLayout';

const MONDAY_WEEK = [
    '2026-04-13',
    '2026-04-14',
    '2026-04-15',
    '2026-04-16',
    '2026-04-17',
    '2026-04-18',
    '2026-04-19',
];

describe('timesheetGridLayout', () => {
    it('makes weekend columns narrower wherever they fall in the week', () => {
        const monday = timesheetGridLayout(MONDAY_WEEK).gridTemplateColumns.split(' minmax');
        // project, 5 weekdays, Sat, Sun, total
        expect(monday[6]).toContain('4.75rem');
        expect(monday[7]).toContain('4.75rem');
        expect(monday[1]).toContain('5.25rem');

        const sundayWeek = ['2026-04-12', ...MONDAY_WEEK.slice(0, 6)];
        const sunday = timesheetGridLayout(sundayWeek).gridTemplateColumns.split(' minmax');
        expect(sunday[1]).toContain('4.75rem');
        expect(sunday[2]).toContain('5.25rem');
    });

    it('needs well under 1280px minus the sidebar for the whole week', () => {
        const { minWidthRem } = timesheetGridLayout(MONDAY_WEEK);
        // 1280px screen - 230px sidebar - scrollbar leaves about 1035px
        expect(minWidthRem * 16).toBeLessThanOrEqual(1000);
    });
});
