import type {
    Member,
    MemberContractCapPeriod,
    MemberEmploymentType,
    UpdateMemberBody,
    UtilizationTargetDefault,
    UtilizationTargetKind,
} from '@/packages/api/src';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';

// Matches the server validation of members.utilization_target and the target defaults (0 to 200 percent)
export const MAX_UTILIZATION_TARGET = 200;

// Matches the server validation of members.contract_cap_seconds (unsigned 32-bit int)
export const MAX_CONTRACT_CAP_SECONDS = 2147483647;

/** The kinds in the order of the resolution (U-D4): job title, then department, then employment type. */
export const utilizationTargetKindOptions: {
    value: UtilizationTargetKind;
    label: string;
    singular: string;
}[] = [
    { value: 'job_title', label: 'Job titles', singular: 'job title' },
    { value: 'department', label: 'Departments', singular: 'department' },
    { value: 'employment_type', label: 'Employment types', singular: 'employment type' },
];

export const contractCapPeriodOptions: { value: MemberContractCapPeriod; label: string }[] = [
    { value: 'month', label: 'Per month' },
    { value: 'contract', label: 'Whole contract' },
];

/** Case-insensitive and trimmed, like the server's matching of target defaults. */
export function normalizeTargetValue(value: string | null | undefined): string {
    return (value ?? '').trim().toLowerCase();
}

export function employmentTypeLabel(value: string): string {
    return (
        employmentTypeOptions.find((option) => option.value === normalizeTargetValue(value))
            ?.label ?? value
    );
}

/** The value of a default as shown to the user: employment types by their label (FTE, Freelance, Crew). */
export function targetDefaultValueLabel(
    targetDefault: Pick<UtilizationTargetDefault, 'kind' | 'value'>
) {
    return targetDefault.kind === 'employment_type'
        ? employmentTypeLabel(targetDefault.value)
        : targetDefault.value;
}

export interface MemberTargetAttributes {
    job_title: string | null | undefined;
    department: string | null | undefined;
    employment_type: MemberEmploymentType | null | undefined;
}

/**
 * The organization default that applies to a member without an own target (U-D4):
 * job title, then department, then employment type. Null when no default matches.
 */
export function resolveInheritedTarget(
    defaults: UtilizationTargetDefault[],
    member: MemberTargetAttributes
): UtilizationTargetDefault | null {
    const values: Record<UtilizationTargetKind, string> = {
        job_title: normalizeTargetValue(member.job_title),
        department: normalizeTargetValue(member.department),
        employment_type: normalizeTargetValue(member.employment_type),
    };
    for (const kind of utilizationTargetKindOptions) {
        const value = values[kind.value];
        if (value === '') {
            continue;
        }
        const match = defaults.find(
            (targetDefault) =>
                targetDefault.kind === kind.value &&
                normalizeTargetValue(targetDefault.value) === value
        );
        if (match) {
            return match;
        }
    }
    return null;
}

/** E.g. "Designer (job title)". */
export function targetSourceLabel(targetDefault: UtilizationTargetDefault): string {
    const kind = utilizationTargetKindOptions.find((option) => option.value === targetDefault.kind);
    return `${targetDefaultValueLabel(targetDefault)} (${kind?.singular ?? targetDefault.kind})`;
}

/** The placeholder of the member's target input, e.g. "80% from Designer (job title)". */
export function inheritedTargetPlaceholder(inherited: UtilizationTargetDefault | null): string {
    if (inherited === null) {
        return 'No target';
    }
    return `${inherited.target}% from ${targetSourceLabel(inherited)}`;
}

function parseNumber(input: number | string | null | undefined): number | null {
    if (input === null || input === undefined) {
        return null;
    }
    if (typeof input === 'string') {
        const trimmed = input.trim();
        if (trimmed === '') {
            return null;
        }
        const value = Number(trimmed.replace(',', '.'));
        return Number.isFinite(value) ? value : null;
    }
    return Number.isFinite(input) ? input : null;
}

/** A target percentage from an input: empty means none (null), otherwise a whole number from 0 to 200. */
export function parseTargetPercent(input: number | string | null | undefined): number | null {
    const value = parseNumber(input);
    if (value === null) {
        return null;
    }
    return Math.min(Math.max(Math.round(value), 0), MAX_UTILIZATION_TARGET);
}

/** A8: a whole-number threshold between min and max (report thresholds), null when empty or out of range. */
export function parseThreshold(
    input: number | string | null | undefined,
    min: number,
    max: number
): number | null {
    const value = parseNumber(input);
    if (value === null || !Number.isInteger(value) || value < min || value > max) {
        return null;
    }
    return value;
}

/** Contract cap hours to seconds, rounded to whole minutes. Empty means no cap (null). */
export function capHoursToSeconds(input: number | string | null | undefined): number | null {
    const value = parseNumber(input);
    if (value === null) {
        return null;
    }
    const seconds = Math.round(Math.max(value, 0) * 60) * 60;
    return Math.min(seconds, MAX_CONTRACT_CAP_SECONDS);
}

/** Contract cap seconds to hours, rounded to two decimals. */
export function capSecondsToHours(seconds: number | null | undefined): number | null {
    if (seconds === null || seconds === undefined) {
        return null;
    }
    return Math.round((seconds / 3600) * 100) / 100;
}

export interface MemberUtilizationFormData {
    // Percent, null inherits the organization default
    utilization_target: number | null;
    // Hours, null means no cap
    contract_cap_hours: number | null;
    contract_cap_period: MemberContractCapPeriod;
}

export function memberUtilizationFormData(
    member: Pick<Member, 'utilization_target' | 'contract_cap_seconds' | 'contract_cap_period'>
): MemberUtilizationFormData {
    return {
        utilization_target: member.utilization_target ?? null,
        contract_cap_hours: capSecondsToHours(member.contract_cap_seconds),
        contract_cap_period: member.contract_cap_period ?? 'month',
    };
}

/**
 * The utilization part of the member update body. Empty hours clear the cap and its period.
 */
export function memberUtilizationBody(form: MemberUtilizationFormData): UpdateMemberBody {
    const capSeconds = capHoursToSeconds(form.contract_cap_hours);
    return {
        utilization_target: parseTargetPercent(form.utilization_target),
        contract_cap_seconds: capSeconds,
        contract_cap_period: capSeconds === null ? null : form.contract_cap_period,
    };
}

export function isCapHintedEmploymentType(type: MemberEmploymentType | null | undefined): boolean {
    return type === 'freelance' || type === 'crew';
}

export interface TargetDefaultGroup {
    kind: UtilizationTargetKind;
    label: string;
    items: UtilizationTargetDefault[];
}

/** Defaults grouped by kind (job titles, departments, employment types), each sorted by value. */
export function groupTargetDefaults(defaults: UtilizationTargetDefault[]): TargetDefaultGroup[] {
    return utilizationTargetKindOptions.map((kind) => ({
        kind: kind.value,
        label: kind.label,
        items: defaults
            .filter((targetDefault) => targetDefault.kind === kind.value)
            .sort((a, b) =>
                targetDefaultValueLabel(a).localeCompare(targetDefaultValueLabel(b), undefined, {
                    sensitivity: 'base',
                })
            ),
    }));
}

/**
 * Suggestions for the value of a new job title or department default: the values the members use,
 * without duplicates (ignoring case) and without the values that already have a default.
 */
export function targetValueSuggestions(
    members: Pick<Member, 'job_title' | 'department'>[],
    kind: 'job_title' | 'department',
    defaults: UtilizationTargetDefault[]
): string[] {
    const taken = new Set(
        defaults
            .filter((targetDefault) => targetDefault.kind === kind)
            .map((targetDefault) => normalizeTargetValue(targetDefault.value))
    );
    const suggestions = new Map<string, string>();
    for (const member of members) {
        const value = (member[kind] ?? '').trim();
        const key = normalizeTargetValue(value);
        if (key === '' || taken.has(key) || suggestions.has(key)) {
            continue;
        }
        suggestions.set(key, value);
    }
    return [...suggestions.values()].sort((a, b) =>
        a.localeCompare(b, undefined, { sensitivity: 'base' })
    );
}

/** Whether a default for this kind and value exists already (ignoring case), apart from `exceptId`. */
export function isDuplicateTargetDefault(
    defaults: UtilizationTargetDefault[],
    kind: UtilizationTargetKind,
    value: string,
    exceptId: string | null = null
): boolean {
    const key = normalizeTargetValue(value);
    return defaults.some(
        (targetDefault) =>
            targetDefault.id !== exceptId &&
            targetDefault.kind === kind &&
            normalizeTargetValue(targetDefault.value) === key
    );
}
