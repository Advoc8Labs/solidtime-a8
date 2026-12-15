import { describe, expect, it } from 'vitest';
import type { UtilizationPerson, UtilizationReport } from '@/packages/api/src';
import { flagChip, flagChipClasses, flagsByMember, sortFlags } from './utilizationFlags';

const MONTH = '2026-12';

function person(memberId: string, flags: string[]): UtilizationPerson {
    return {
        member_id: memberId,
        name: memberId,
        job_title: null,
        department: null,
        employment_type: 'fte',
        is_placeholder: false,
        target: 80,
        target_source: 'member',
        contract_cap: null,
        plan_accuracy: null,
        months: {
            [MONTH]: {
                capacity_seconds: 0,
                target_seconds: 0,
                planned_billable_seconds: 0,
                planned_internal_seconds: 0,
                planned_tentative_seconds: 0,
                actual_billable_seconds: 0,
                actual_non_billable_seconds: 0,
                actual_internal_seconds: 0,
                utilization: null,
                planned_utilization: null,
                variance: null,
                contract_cap_used_seconds: null,
                flags,
            },
        },
    };
}

describe('sortFlags', () => {
    it('puts the most important flag first and unknown flags last', () => {
        expect(sortFlags(['off_plan', 'something', 'bench', 'cap_over'])).toEqual([
            'cap_over',
            'bench',
            'off_plan',
            'something',
        ]);
    });
});

describe('flagsByMember', () => {
    it('keeps only members with flags in the month', () => {
        const report: UtilizationReport = {
            months: [MONTH],
            current_month: MONTH,
            people: [person('a', ['off_plan', 'over_capacity']), person('b', [])],
            totals: {},
        };
        expect(flagsByMember(report, MONTH)).toEqual({ a: ['over_capacity', 'off_plan'] });
        expect(flagsByMember(report, '2027-01')).toEqual({});
        expect(flagsByMember(undefined, MONTH)).toEqual({});
    });
});

describe('flagChip', () => {
    it('shows the most important flag and counts the others', () => {
        expect(flagChip(['off_plan', 'bench'])).toEqual({
            label: 'bench +1',
            title: 'Utilization this month: Firm billable plan more than 10 points under target · More than 20% of tracked time on unplanned work',
            tone: 'amber',
        });
    });

    it('uses the amber band of the organization for under target', () => {
        expect(flagChip(['under_target'], 5)?.title).toBe(
            'Utilization this month: Completed month, more than 5 points under target.'
        );
        expect(flagChip(['under_target'])?.title).toBe(
            'Utilization this month: Completed month, more than 10 points under target.'
        );
    });

    it('shows one flag without a count', () => {
        expect(flagChip(['cap_over'])?.label).toBe('over cap');
        expect(flagChip(['cap_over'])?.tone).toBe('red');
    });

    it('labels unknown flags from their name', () => {
        expect(flagChip(['new_flag'])).toEqual({
            label: 'new flag',
            title: 'Utilization this month: new_flag',
            tone: 'neutral',
        });
    });

    it('is null without flags', () => {
        expect(flagChip([])).toBeNull();
        expect(flagChip(undefined)).toBeNull();
    });

    it('has classes per tone', () => {
        expect(flagChipClasses('red')).toContain('red');
        expect(flagChipClasses('neutral')).toContain('bg-secondary');
    });
});
