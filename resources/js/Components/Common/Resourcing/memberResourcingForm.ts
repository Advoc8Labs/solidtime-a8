import type {
    Member,
    MemberEmploymentType,
    MemberLeaveKind,
    UpdateMemberBody,
    Weekday,
} from '@/packages/api/src';

export const ALL_WEEKDAYS: Weekday[] = [
    'monday',
    'tuesday',
    'wednesday',
    'thursday',
    'friday',
    'saturday',
    'sunday',
];

// Matches Member::effectiveWorkingDays() on the server: null means monday to friday
export const DEFAULT_WORKING_DAYS: Weekday[] = [
    'monday',
    'tuesday',
    'wednesday',
    'thursday',
    'friday',
];

// Matches Member::DEFAULT_WEEKLY_CAPACITY on the server: null means 40 hours
export const DEFAULT_WEEKLY_CAPACITY_HOURS = 40;

export const MAX_WEEKLY_CAPACITY_HOURS = 168;

export const employmentTypeOptions: { value: MemberEmploymentType; label: string }[] = [
    { value: 'fte', label: 'FTE' },
    { value: 'freelance', label: 'Freelance' },
    { value: 'crew', label: 'Crew' },
];

export const leaveKindOptions: { value: MemberLeaveKind; label: string }[] = [
    { value: 'holiday', label: 'Holiday' },
    { value: 'sick', label: 'Sick' },
    { value: 'other', label: 'Other' },
];

export function leaveKindLabel(kind: MemberLeaveKind): string {
    return leaveKindOptions.find((option) => option.value === kind)?.label ?? kind;
}

export interface MemberResourcingFormData {
    employment_type: MemberEmploymentType;
    job_title: string;
    department: string;
    // Hours per week, null means the organization default
    weekly_capacity_hours: number | null;
    working_days: Weekday[];
    // Cents per hour, only sent with the resourcing:view-costs permission
    cost_rate: number | null;
    // Dates in the format YYYY-MM-DD
    available_from: string | null;
    available_until: string | null;
}

/**
 * Seconds to hours, rounded to two decimals. Null stays null (the default capacity).
 */
export function secondsToHours(seconds: number | null | undefined): number | null {
    if (seconds === null || seconds === undefined) {
        return null;
    }
    return Math.round((seconds / 3600) * 100) / 100;
}

/**
 * Hours to whole seconds, rounded to whole minutes. Empty input means the default capacity (null).
 * Values are clamped to the range the server accepts (0 to 168 hours).
 */
export function hoursToSeconds(hours: number | string | null | undefined): number | null {
    if (hours === null || hours === undefined || hours === '') {
        return null;
    }
    const value = typeof hours === 'string' ? Number(hours.replace(',', '.')) : hours;
    if (!Number.isFinite(value)) {
        return null;
    }
    const clamped = Math.min(Math.max(value, 0), MAX_WEEKLY_CAPACITY_HOURS);
    return Math.round(clamped * 60) * 60;
}

/**
 * A money amount (e.g. 80.50) to cents. Empty input means no rate (null), negative values become 0.
 */
export function amountToCents(amount: number | string | null | undefined): number | null {
    if (amount === null || amount === undefined || amount === '') {
        return null;
    }
    const value = typeof amount === 'string' ? Number(amount.replace(',', '.')) : amount;
    if (!Number.isFinite(value)) {
        return null;
    }
    return Math.max(0, Math.round(value * 100));
}

export function centsToAmount(cents: number | null | undefined): number | null {
    if (cents === null || cents === undefined) {
        return null;
    }
    return cents / 100;
}

/**
 * Sorts working days from monday to sunday and removes duplicates.
 */
export function sortWorkingDays(days: Weekday[]): Weekday[] {
    return ALL_WEEKDAYS.filter((day) => days.includes(day));
}

/**
 * Turns a working day on or off. The last working day can not be turned off, a member always works at least one day.
 */
export function toggleWorkingDay(days: Weekday[], day: Weekday): Weekday[] {
    if (days.includes(day)) {
        if (days.length <= 1) {
            return sortWorkingDays(days);
        }
        return sortWorkingDays(days.filter((selected) => selected !== day));
    }
    return sortWorkingDays([...days, day]);
}

/**
 * The working days for the API: monday to friday is the default and is sent as null.
 */
export function workingDaysForBody(days: Weekday[]): Weekday[] | null {
    const sorted = sortWorkingDays(days);
    if (
        sorted.length === DEFAULT_WORKING_DAYS.length &&
        sorted.every((day, index) => day === DEFAULT_WORKING_DAYS[index])
    ) {
        return null;
    }
    return sorted;
}

export function memberResourcingFormData(member: Member): MemberResourcingFormData {
    return {
        employment_type: member.employment_type ?? 'fte',
        job_title: member.job_title ?? '',
        department: member.department ?? '',
        weekly_capacity_hours: secondsToHours(member.weekly_capacity),
        working_days: sortWorkingDays(
            (member.working_days as Weekday[] | null) ?? DEFAULT_WORKING_DAYS
        ),
        cost_rate: member.cost_rate ?? null,
        available_from: member.available_from ?? null,
        available_until: member.available_until ?? null,
    };
}

function emptyToNull(value: string): string | null {
    const trimmed = value.trim();
    return trimmed === '' ? null : trimmed;
}

/**
 * The resourcing part of the member update body. The cost rate is only included if the user may set it,
 * the server rejects it otherwise.
 */
export function memberResourcingBody(
    form: MemberResourcingFormData,
    includeCostRate: boolean
): UpdateMemberBody {
    const body: UpdateMemberBody = {
        employment_type: form.employment_type,
        job_title: emptyToNull(form.job_title),
        department: emptyToNull(form.department),
        weekly_capacity: hoursToSeconds(form.weekly_capacity_hours),
        working_days: workingDaysForBody(form.working_days),
        available_from: form.available_from,
        available_until: form.available_until,
    };
    if (includeCostRate) {
        body.cost_rate = form.cost_rate;
    }
    return body;
}

/**
 * Whether the availability window is valid: the end may not be before the start.
 */
export function isAvailabilityWindowValid(from: string | null, until: string | null): boolean {
    if (from === null || until === null) {
        return true;
    }
    // Dates in the format YYYY-MM-DD compare correctly as strings
    return until >= from;
}
