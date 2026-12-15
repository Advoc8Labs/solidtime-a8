import { describe, expect, it } from 'vitest';
import { noProjectRateExplanation } from './projectRate';

describe('noProjectRateExplanation', () => {
    it('names the organization rate when there is one', () => {
        expect(noProjectRateExplanation('€80.00')).toBe(
            'No project rate. Each person is billed at their own member rate, or the organization rate (€80.00) if they have none. Rates set under Project Members override both.'
        );
    });

    it('works without an organization rate', () => {
        expect(noProjectRateExplanation(null)).toContain(
            'or the organization rate if they have none'
        );
    });
});
