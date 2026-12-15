import { describe, expect, it } from 'vitest';
import {
    axisHoursLabel,
    chartAriaLabel,
    chartSummaryRows,
    pieTooltipText,
    shareOfTotal,
} from './reportingChartText';

describe('axisHoursLabel', () => {
    it('shows hours, with a decimal for small values', () => {
        expect(axisHoursLabel(0)).toBe('0 h');
        expect(axisHoursLabel(5400)).toBe('1.5 h');
        expect(axisHoursLabel(36000)).toBe('10 h');
        expect(axisHoursLabel(45 * 3600 + 1200)).toBe('45 h');
    });
});

describe('chartSummaryRows', () => {
    it('pairs labels with formatted values', () => {
        expect(chartSummaryRows(['Mon', null], [3600, 0], (s) => `${s / 3600}h`)).toEqual([
            { label: 'Mon', value: '1h' },
            { label: '', value: '0h' },
        ]);
    });
});

describe('pieTooltipText', () => {
    it('adds the share of the total', () => {
        expect(pieTooltipText('Website', '2h 30min', 25)).toBe('Website: 2h 30min (25%)');
        expect(pieTooltipText('Website', '2h', 33.333)).toBe('Website: 2h (33.3%)');
        expect(pieTooltipText('Website', '2h', undefined)).toBe('Website: 2h');
    });
});

describe('shareOfTotal', () => {
    it('rounds to whole percent and handles an empty total', () => {
        expect(shareOfTotal(1, 3)).toBe('33%');
        expect(shareOfTotal(5, 0)).toBe('0%');
    });
});

describe('chartAriaLabel', () => {
    it('lists the figures and cuts long lists', () => {
        expect(chartAriaLabel('Tracked time per date', [])).toBe('Tracked time per date: no data');
        expect(
            chartAriaLabel('Tracked time by group', [
                { label: 'Website', value: '2h', share: '50%' },
                { label: 'App', value: '2h', share: '50%' },
            ])
        ).toBe('Tracked time by group: Website 2h (50%), App 2h (50%)');
        const rows = Array.from({ length: 4 }, (_, i) => ({ label: `D${i}`, value: '1h' }));
        expect(chartAriaLabel('T', rows, 2)).toBe('T: D0 1h, D1 1h, and 2 more');
    });
});
