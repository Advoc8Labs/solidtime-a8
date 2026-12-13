import { describe, expect, it } from 'vitest';
import type { Member } from '@/packages/api/src';
import {
    amountToCents,
    centsToAmount,
    hoursToSeconds,
    isAvailabilityWindowValid,
    memberResourcingBody,
    memberResourcingFormData,
    secondsToHours,
    sortWorkingDays,
    toggleWorkingDay,
    workingDaysForBody,
} from './memberResourcingForm';

function member(overrides: Partial<Member> = {}): Member {
    return {
        id: 'member-id',
        user_id: 'user-id',
        name: 'Omar Haddad',
        email: 'omar@example.com',
        role: 'employee',
        is_placeholder: false,
        billable_rate: null,
        employment_type: 'fte',
        job_title: null,
        department: null,
        weekly_capacity: null,
        working_days: null,
        available_from: null,
        available_until: null,
        timesheet_approver_member_id: null,
        utilization_target: null,
        contract_cap_seconds: null,
        contract_cap_period: null,
        ...overrides,
    };
}

describe('hoursToSeconds', () => {
    it('converts hours per week to seconds', () => {
        expect(hoursToSeconds(40)).toBe(144000);
        expect(hoursToSeconds(32.5)).toBe(117000);
        expect(hoursToSeconds('7,5')).toBe(27000);
    });

    it('rounds to whole minutes', () => {
        expect(hoursToSeconds(1.0001)).toBe(3600);
        expect(hoursToSeconds(0.255)).toBe(900);
    });

    it('treats empty input as the default capacity', () => {
        expect(hoursToSeconds(null)).toBeNull();
        expect(hoursToSeconds(undefined)).toBeNull();
        expect(hoursToSeconds('')).toBeNull();
        expect(hoursToSeconds('abc')).toBeNull();
    });

    it('clamps to 0 to 168 hours', () => {
        expect(hoursToSeconds(-5)).toBe(0);
        expect(hoursToSeconds(200)).toBe(168 * 3600);
    });
});

describe('secondsToHours', () => {
    it('converts seconds to hours', () => {
        expect(secondsToHours(144000)).toBe(40);
        expect(secondsToHours(117000)).toBe(32.5);
        expect(secondsToHours(1000)).toBe(0.28);
    });

    it('keeps null for the default capacity', () => {
        expect(secondsToHours(null)).toBeNull();
        expect(secondsToHours(undefined)).toBeNull();
    });
});

describe('working days', () => {
    it('sorts from monday to sunday and drops duplicates', () => {
        expect(sortWorkingDays(['sunday', 'monday', 'monday', 'wednesday'])).toEqual([
            'monday',
            'wednesday',
            'sunday',
        ]);
    });

    it('turns a day on and off', () => {
        expect(toggleWorkingDay(['monday', 'tuesday'], 'saturday')).toEqual([
            'monday',
            'tuesday',
            'saturday',
        ]);
        expect(toggleWorkingDay(['monday', 'tuesday'], 'monday')).toEqual(['tuesday']);
    });

    it('keeps the last working day', () => {
        expect(toggleWorkingDay(['friday'], 'friday')).toEqual(['friday']);
    });

    it('sends monday to friday as the default (null)', () => {
        expect(
            workingDaysForBody(['friday', 'thursday', 'wednesday', 'tuesday', 'monday'])
        ).toBeNull();
        expect(workingDaysForBody(['monday', 'tuesday', 'wednesday', 'thursday'])).toEqual([
            'monday',
            'tuesday',
            'wednesday',
            'thursday',
        ]);
    });
});

describe('memberResourcingFormData', () => {
    it('fills the defaults for a member without resourcing fields', () => {
        expect(memberResourcingFormData(member())).toEqual({
            employment_type: 'fte',
            job_title: '',
            department: '',
            weekly_capacity_hours: null,
            working_days: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            cost_rate: null,
            available_from: null,
            available_until: null,
        });
    });

    it('takes the values of the member', () => {
        const data = memberResourcingFormData(
            member({
                employment_type: 'freelance',
                job_title: 'Video Editor',
                weekly_capacity: 30 * 3600,
                working_days: ['thursday', 'monday'],
                cost_rate: 8000,
                available_from: '2026-11-01',
                available_until: '2027-03-31',
            })
        );
        expect(data.employment_type).toBe('freelance');
        expect(data.weekly_capacity_hours).toBe(30);
        expect(data.working_days).toEqual(['monday', 'thursday']);
        expect(data.cost_rate).toBe(8000);
        expect(data.available_until).toBe('2027-03-31');
    });
});

describe('memberResourcingBody', () => {
    const form = {
        employment_type: 'crew' as const,
        job_title: '  Gaffer ',
        department: '',
        weekly_capacity_hours: 20,
        working_days: ['monday' as const, 'saturday' as const],
        cost_rate: 4500,
        available_from: '2027-01-04',
        available_until: null,
    };

    it('builds the update body with seconds and nulls for empty text', () => {
        expect(memberResourcingBody(form, true)).toEqual({
            employment_type: 'crew',
            job_title: 'Gaffer',
            department: null,
            weekly_capacity: 72000,
            working_days: ['monday', 'saturday'],
            available_from: '2027-01-04',
            available_until: null,
            cost_rate: 4500,
        });
    });

    it('leaves out the cost rate without the costs permission', () => {
        expect(memberResourcingBody(form, false)).not.toHaveProperty('cost_rate');
    });
});

describe('isAvailabilityWindowValid', () => {
    it('accepts open windows and the same day', () => {
        expect(isAvailabilityWindowValid(null, '2027-01-01')).toBe(true);
        expect(isAvailabilityWindowValid('2027-01-01', null)).toBe(true);
        expect(isAvailabilityWindowValid('2027-01-01', '2027-01-01')).toBe(true);
    });

    it('rejects an end before the start', () => {
        expect(isAvailabilityWindowValid('2027-02-01', '2027-01-31')).toBe(false);
    });
});

describe('cost rate amounts', () => {
    it('converts an amount to cents and back', () => {
        expect(amountToCents(80.5)).toBe(8050);
        expect(amountToCents('19,99')).toBe(1999);
        expect(amountToCents('')).toBeNull();
        expect(amountToCents(-3)).toBe(0);
        expect(centsToAmount(8050)).toBe(80.5);
        expect(centsToAmount(null)).toBeNull();
    });
});
