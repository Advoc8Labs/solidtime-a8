import { describe, expect, it } from 'vitest';
import type { UtilizationTargetDefault, UtilizationTargetKind } from '@/packages/api/src';
import {
    parseThreshold,
    capHoursToSeconds,
    capSecondsToHours,
    groupTargetDefaults,
    inheritedTargetPlaceholder,
    isCapHintedEmploymentType,
    isDuplicateTargetDefault,
    MAX_CONTRACT_CAP_SECONDS,
    memberUtilizationBody,
    memberUtilizationFormData,
    parseTargetPercent,
    resolveInheritedTarget,
    targetSourceLabel,
    targetValueSuggestions,
} from './utilizationSettings';

function targetDefault(
    kind: UtilizationTargetKind,
    value: string,
    target: number,
    id = `${kind}-${value}`
): UtilizationTargetDefault {
    return { id, kind, value, target, created_at: null, updated_at: null };
}

const defaults = [
    targetDefault('employment_type', 'fte', 70),
    targetDefault('department', 'Creative', 75),
    targetDefault('job_title', 'Designer', 80),
];

describe('resolveInheritedTarget', () => {
    it('prefers the job title over the department and the employment type', () => {
        const result = resolveInheritedTarget(defaults, {
            job_title: 'Designer',
            department: 'Creative',
            employment_type: 'fte',
        });
        expect(result?.target).toBe(80);
        expect(result?.kind).toBe('job_title');
    });

    it('falls back to the department, then the employment type', () => {
        expect(
            resolveInheritedTarget(defaults, {
                job_title: 'Producer',
                department: 'Creative',
                employment_type: 'fte',
            })?.kind
        ).toBe('department');
        expect(
            resolveInheritedTarget(defaults, {
                job_title: null,
                department: 'Ops',
                employment_type: 'fte',
            })?.kind
        ).toBe('employment_type');
    });

    it('matches case-insensitively and ignores surrounding whitespace', () => {
        const result = resolveInheritedTarget(defaults, {
            job_title: '  designer ',
            department: null,
            employment_type: 'crew',
        });
        expect(result?.target).toBe(80);
    });

    it('returns null when nothing matches', () => {
        expect(
            resolveInheritedTarget(defaults, {
                job_title: '',
                department: '  ',
                employment_type: 'freelance',
            })
        ).toBeNull();
        expect(
            resolveInheritedTarget([], {
                job_title: 'Designer',
                department: 'Creative',
                employment_type: 'fte',
            })
        ).toBeNull();
    });
});

describe('inheritedTargetPlaceholder', () => {
    it('names the target and its source', () => {
        expect(inheritedTargetPlaceholder(defaults[2]!)).toBe('80% from Designer (job title)');
        expect(inheritedTargetPlaceholder(defaults[1]!)).toBe('75% from Creative (department)');
        expect(inheritedTargetPlaceholder(defaults[0]!)).toBe('70% from FTE (employment type)');
    });

    it('says when there is no target', () => {
        expect(inheritedTargetPlaceholder(null)).toBe('No target');
    });

    it('labels employment types', () => {
        expect(targetSourceLabel(targetDefault('employment_type', 'freelance', 50))).toBe(
            'Freelance (employment type)'
        );
    });
});

describe('parseTargetPercent', () => {
    it('treats empty input as no target', () => {
        expect(parseTargetPercent(null)).toBeNull();
        expect(parseTargetPercent('')).toBeNull();
        expect(parseTargetPercent('  ')).toBeNull();
        expect(parseTargetPercent('abc')).toBeNull();
    });

    it('rounds and clamps to 0 to 200', () => {
        expect(parseTargetPercent('80')).toBe(80);
        expect(parseTargetPercent(79.6)).toBe(80);
        expect(parseTargetPercent(-5)).toBe(0);
        expect(parseTargetPercent(250)).toBe(200);
        expect(parseTargetPercent(0)).toBe(0);
    });
});

describe('contract cap hours and seconds', () => {
    it('converts hours to seconds rounded to whole minutes', () => {
        expect(capHoursToSeconds(80)).toBe(288000);
        expect(capHoursToSeconds('1,5')).toBe(5400);
        expect(capHoursToSeconds(0.0101)).toBe(60);
        expect(capHoursToSeconds(0)).toBe(0);
    });

    it('treats empty input as no cap and clamps to the server range', () => {
        expect(capHoursToSeconds('')).toBeNull();
        expect(capHoursToSeconds(null)).toBeNull();
        expect(capHoursToSeconds(-3)).toBe(0);
        expect(capHoursToSeconds(10_000_000)).toBe(MAX_CONTRACT_CAP_SECONDS);
    });

    it('converts seconds back to hours', () => {
        expect(capSecondsToHours(288000)).toBe(80);
        expect(capSecondsToHours(5400)).toBe(1.5);
        expect(capSecondsToHours(null)).toBeNull();
    });
});

describe('member utilization form', () => {
    it('reads the member fields with a monthly cap period by default', () => {
        expect(
            memberUtilizationFormData({
                utilization_target: null,
                contract_cap_seconds: null,
                contract_cap_period: null,
            })
        ).toEqual({
            utilization_target: null,
            contract_cap_hours: null,
            contract_cap_period: 'month',
        });
        expect(
            memberUtilizationFormData({
                utilization_target: 85,
                contract_cap_seconds: 360000,
                contract_cap_period: 'contract',
            })
        ).toEqual({
            utilization_target: 85,
            contract_cap_hours: 100,
            contract_cap_period: 'contract',
        });
    });

    it('sends the target and the cap with its period', () => {
        expect(
            memberUtilizationBody({
                utilization_target: 85,
                contract_cap_hours: 100,
                contract_cap_period: 'contract',
            })
        ).toEqual({
            utilization_target: 85,
            contract_cap_seconds: 360000,
            contract_cap_period: 'contract',
        });
    });

    it('clears the cap and its period when the hours are empty', () => {
        expect(
            memberUtilizationBody({
                utilization_target: null,
                contract_cap_hours: null,
                contract_cap_period: 'contract',
            })
        ).toEqual({
            utilization_target: null,
            contract_cap_seconds: null,
            contract_cap_period: null,
        });
    });

    it('hints the cap for freelancers and crew only', () => {
        expect(isCapHintedEmploymentType('freelance')).toBe(true);
        expect(isCapHintedEmploymentType('crew')).toBe(true);
        expect(isCapHintedEmploymentType('fte')).toBe(false);
    });
});

describe('groupTargetDefaults', () => {
    it('groups by kind in resolution order and sorts by value', () => {
        const groups = groupTargetDefaults([
            targetDefault('job_title', 'producer', 60),
            targetDefault('job_title', 'Designer', 80),
            targetDefault('employment_type', 'crew', 50),
        ]);
        expect(groups.map((group) => group.label)).toEqual([
            'Job titles',
            'Departments',
            'Employment types',
        ]);
        expect(groups[0]!.items.map((item) => item.value)).toEqual(['Designer', 'producer']);
        expect(groups[1]!.items).toEqual([]);
        expect(groups[2]!.items.map((item) => item.value)).toEqual(['crew']);
    });
});

describe('targetValueSuggestions', () => {
    const members = [
        { job_title: 'Designer', department: 'Creative' },
        { job_title: ' designer ', department: null },
        { job_title: 'Producer', department: 'creative' },
        { job_title: null, department: 'Accounts' },
        { job_title: '  ', department: '' },
    ];

    it('lists the distinct values of the members without existing defaults', () => {
        expect(targetValueSuggestions(members, 'job_title', [])).toEqual(['Designer', 'Producer']);
        expect(targetValueSuggestions(members, 'department', [])).toEqual(['Accounts', 'Creative']);
        expect(
            targetValueSuggestions(members, 'job_title', [
                targetDefault('job_title', 'DESIGNER', 80),
                targetDefault('department', 'Producer', 80),
            ])
        ).toEqual(['Producer']);
    });
});

describe('isDuplicateTargetDefault', () => {
    it('compares kind and value ignoring case, skipping the edited default', () => {
        expect(isDuplicateTargetDefault(defaults, 'job_title', ' designer')).toBe(true);
        expect(isDuplicateTargetDefault(defaults, 'department', 'Designer')).toBe(false);
        expect(
            isDuplicateTargetDefault(defaults, 'job_title', 'Designer', 'job_title-Designer')
        ).toBe(false);
    });
});

describe('parseThreshold', () => {
    it('accepts whole numbers in range only', () => {
        expect(parseThreshold('10', 1, 100)).toBe(10);
        expect(parseThreshold(' 0 ', 0, 100)).toBe(0);
        expect(parseThreshold('0', 1, 100)).toBeNull();
        expect(parseThreshold('101', 1, 100)).toBeNull();
        expect(parseThreshold('7.5', 1, 100)).toBeNull();
        expect(parseThreshold('', 1, 100)).toBeNull();
    });
});
