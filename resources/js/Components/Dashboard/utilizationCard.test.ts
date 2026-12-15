import { describe, expect, it } from 'vitest';
import type { UtilizationMonth, UtilizationPerson, UtilizationReport } from '@/packages/api/src';
import {
    barPercent,
    blendedTarget,
    expectedToDate,
    isBehindPace,
    monthElapsedShare,
    monthOf,
    peopleBehindPace,
    personSummary,
    teamSummary,
    toneLabel,
    utilizationTone,
} from './utilizationCard';

const HOUR = 3600;
const MONTH = '2026-12';

function month(overrides: Partial<UtilizationMonth> = {}): UtilizationMonth {
    return {
        capacity_seconds: 160 * HOUR,
        target_seconds: 128 * HOUR,
        planned_billable_seconds: 120 * HOUR,
        planned_internal_seconds: 0,
        planned_tentative_seconds: 0,
        actual_billable_seconds: 64 * HOUR,
        actual_non_billable_seconds: 0,
        actual_internal_seconds: 0,
        utilization: 40,
        planned_utilization: 75,
        variance: -40,
        contract_cap_used_seconds: null,
        flags: [],
        ...overrides,
    };
}

function person(
    name: string,
    target: number | null,
    figures: Partial<UtilizationMonth> = {}
): UtilizationPerson {
    return {
        member_id: `m-${name}`,
        name,
        job_title: null,
        department: null,
        employment_type: 'fte',
        is_placeholder: false,
        target,
        target_source: target === null ? null : 'member',
        contract_cap: null,
        plan_accuracy: null,
        months: { [MONTH]: month(figures) },
    };
}

function report(
    people: UtilizationPerson[],
    totals: Partial<UtilizationMonth> = {}
): UtilizationReport {
    return {
        months: [MONTH],
        current_month: MONTH,
        people,
        totals: { [MONTH]: month({ flags: [], ...totals }) },
    };
}

describe('monthOf', () => {
    it('returns the month of a day', () => {
        expect(monthOf('2026-12-16')).toBe('2026-12');
    });
});

describe('monthElapsedShare', () => {
    it('counts weekdays up to and including today', () => {
        // December 2026 has 23 weekdays; the 1st (tuesday) to the 16th (wednesday) has 12
        expect(monthElapsedShare('2026-12-16')).toBeCloseTo(12 / 23);
    });

    it('is 1 on the last day of the month', () => {
        expect(monthElapsedShare('2026-12-31')).toBe(1);
    });

    it('ignores weekend days before the first weekday', () => {
        // 2026-11-01 is a sunday
        expect(monthElapsedShare('2026-11-01')).toBe(0);
    });
});

describe('pace', () => {
    it('expects the elapsed share of the target', () => {
        expect(expectedToDate(80, 0.5)).toBe(40);
        expect(expectedToDate(null, 0.5)).toBeNull();
    });

    it('is behind only more than 10 points under the expected part', () => {
        expect(isBehindPace(29, 80, 0.5)).toBe(true);
        expect(isBehindPace(30, 80, 0.5)).toBe(false);
        expect(isBehindPace(null, 80, 0.5)).toBe(false);
        expect(isBehindPace(10, null, 0.5)).toBe(false);
    });

    it('colours utilization against the expected part', () => {
        expect(utilizationTone(40, 80, 0.5)).toBe('good');
        expect(utilizationTone(31, 80, 0.5)).toBe('close');
        expect(utilizationTone(20, 80, 0.5)).toBe('behind');
        expect(utilizationTone(20, null, 0.5)).toBe('none');
        expect(utilizationTone(null, 80, 0.5)).toBe('none');
    });
});

describe('personSummary', () => {
    it('summarizes the own month without money', () => {
        const summary = personSummary(person('Sam', 80), MONTH, 0.5);
        expect(summary).toEqual({
            utilization: 40,
            target: 80,
            expected: 40,
            billableSeconds: 64 * HOUR,
            capacitySeconds: 160 * HOUR,
            targetSeconds: 128 * HOUR,
            plannedUtilization: 75,
            tone: 'good',
        });
        expect(summary).not.toHaveProperty('money');
    });

    it('is null without the person or the month', () => {
        expect(personSummary(undefined, MONTH, 0.5)).toBeNull();
        expect(personSummary(person('Sam', 80), '2027-01', 0.5)).toBeNull();
    });
});

describe('team', () => {
    it('blends the targets of the people with a target by capacity', () => {
        const people = [
            person('Sam', 80, { capacity_seconds: 100 * HOUR, target_seconds: 80 * HOUR }),
            person('Alex', 50, { capacity_seconds: 50 * HOUR, target_seconds: 25 * HOUR }),
            person('Kim', null, { capacity_seconds: 100 * HOUR, target_seconds: null }),
        ];
        expect(blendedTarget(people, MONTH)).toBe(70);
        expect(blendedTarget([people[2]!], MONTH)).toBeNull();
    });

    it('lists the people behind pace, most behind first', () => {
        const people = [
            person('Sam', 80, { utilization: 20 }),
            person('Alex', 80, { utilization: 5 }),
            person('Kim', 80, { utilization: 35 }),
            person('Robin', null, { utilization: 0 }),
        ];
        expect(peopleBehindPace(people, MONTH, 0.5).map((p) => p.name)).toEqual(['Alex', 'Sam']);
    });

    it('summarizes the totals of the report', () => {
        const people = [person('Sam', 80, { utilization: 10 }), person('Alex', null)];
        const summary = teamSummary(
            report(people, { utilization: 30, actual_billable_seconds: 96 * HOUR }),
            MONTH,
            0.5
        );
        expect(summary?.utilization).toBe(30);
        expect(summary?.target).toBe(80);
        expect(summary?.expected).toBe(40);
        expect(summary?.billableSeconds).toBe(96 * HOUR);
        expect(summary?.tone).toBe('close');
        expect(summary?.behindPace.map((p) => p.name)).toEqual(['Sam']);
        expect(summary?.peopleCount).toBe(2);
    });

    it('is null without a report', () => {
        expect(teamSummary(undefined, MONTH, 0.5)).toBeNull();
    });
});

describe('barPercent', () => {
    it('scales to 100% or the largest value', () => {
        expect(barPercent(40)).toBe(40);
        expect(barPercent(50, 200)).toBe(25);
        expect(barPercent(150, 80)).toBe(100);
        expect(barPercent(null)).toBe(0);
    });
});

describe('toneLabel', () => {
    it('names each tone in words', () => {
        expect(toneLabel('good')).toBe('On track');
        expect(toneLabel('close')).toBe('Slightly behind');
        expect(toneLabel('behind')).toBe('Behind');
        expect(toneLabel('none')).toBeNull();
    });
});
