import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import {
    api,
    type MyTimesheet,
    type TimesheetDay,
    type TimesheetDayStatus,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canSubmitTimesheet } from '@/utils/permissions';
import { useNotificationsStore } from '@/utils/notification';

export const TIMESHEET_DAYS_KEY = 'timesheetDays';
export const TIMESHEET_SUMMARY_KEY = 'timesheetSummary';
export const TIMESHEET_APPROVALS_KEY = 'timesheetApprovals';

export const timesheetDayStatusLabels: Record<TimesheetDayStatus, string> = {
    submitted: 'Submitted',
    approved: 'Approved',
    returned: 'Returned',
};

/** Submitted and approved days are locked until the approver returns them */
export function isTimesheetDayLocked(day: TimesheetDay | undefined): boolean {
    return day !== undefined && day.status !== 'returned';
}

export function lockedReason(day: TimesheetDay): string {
    return day.status === 'approved'
        ? 'This day is approved. Ask your approver to reopen it (Submit timesheet → Ask to reopen) to make changes.'
        : 'This day is submitted. Withdraw it (Submit timesheet → Withdraw) to make changes.';
}

/**
 * The member's own submitted, approved and returned days of the week starting at `weekStart` (YYYY-MM-DD).
 */
export function useMyTimesheetDaysQuery(weekStart: MaybeRefOrGetter<string>) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const range = computed(() => {
        const start = toValue(weekStart);
        const end = new Date(`${start}T00:00:00Z`);
        end.setUTCDate(end.getUTCDate() + 6);
        return { start, end: end.toISOString().slice(0, 10) };
    });
    return useQuery({
        queryKey: computed(() => [
            TIMESHEET_DAYS_KEY,
            organizationId.value,
            range.value.start,
            range.value.end,
        ]),
        queryFn: () =>
            api.getMyTimesheetDays({
                params: { organization: organizationId.value! },
                queries: range.value,
            }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value && canSubmitTimesheet(),
        staleTime: 1000 * 30,
    });
}

export function useTimesheetSummaryQuery() {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => [TIMESHEET_SUMMARY_KEY, organizationId.value]),
        queryFn: () =>
            api.getMyTimesheetSummary({ params: { organization: organizationId.value! } }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value && canSubmitTimesheet(),
        staleTime: 1000 * 60,
        refetchInterval: 1000 * 60 * 2,
    });
}

/**
 * Submit and withdraw days of the current member, and ask to reopen approved days. All answer with the week as it is now.
 */
export function useTimesheetSubmission() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_DAYS_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_SUMMARY_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_APPROVALS_KEY] });
    }

    const submit = useMutation({
        mutationFn: (dates: string[]): Promise<{ data: MyTimesheet }> =>
            handleApiRequestNotifications(
                () =>
                    api.submitTimesheetDays(
                        { dates },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                dates.length === 1 ? 'Day submitted' : `${dates.length} days submitted`,
                'Failed to submit the timesheet'
            ),
        onSettled: invalidate,
    });

    const withdraw = useMutation({
        mutationFn: (dates: string[]): Promise<{ data: MyTimesheet }> =>
            handleApiRequestNotifications(
                () =>
                    api.withdrawTimesheetDays(
                        { dates },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                dates.length === 1 ? 'Day withdrawn' : `${dates.length} days withdrawn`,
                'Failed to withdraw the submission'
            ),
        onSettled: invalidate,
    });

    const requestReopen = useMutation({
        mutationFn: ({
            dates,
            message,
        }: {
            dates: string[];
            message: string | null;
        }): Promise<{ data: MyTimesheet }> =>
            handleApiRequestNotifications(
                () =>
                    api.requestTimesheetReopen(
                        { dates, message },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                'Asked your approver to reopen',
                'Failed to ask for a reopen'
            ),
        onSettled: invalidate,
    });

    return { submit, withdraw, requestReopen };
}

/**
 * Filters for the approvals list. Pending days are all returned; approved and returned days only
 * for the last `historyDays` days, or from `since` (YYYY-MM-DD) when that is earlier, e.g. when a
 * reopen request is about an older day.
 */
export function timesheetApprovalsQueryParams(
    status: TimesheetDayStatus,
    historyDays: number,
    since: string | null,
    today: Date = new Date()
): { status: TimesheetDayStatus; start?: string } {
    if (status === 'submitted') {
        return { status };
    }
    const start = new Date(today);
    start.setDate(start.getDate() - historyDays);
    const defaultStart = start.toISOString().slice(0, 10);
    const validSince = since !== null && /^\d{4}-\d{2}-\d{2}$/.test(since) ? since : null;
    return {
        status,
        start: validSince !== null && validSince < defaultStart ? validSince : defaultStart,
    };
}

/**
 * Days the current member can review, see timesheetApprovalsQueryParams for the date range.
 */
export function useTimesheetApprovalsQuery(
    status: MaybeRefOrGetter<TimesheetDayStatus>,
    since: MaybeRefOrGetter<string | null> = null,
    historyDays = 56
) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const queries = computed(() =>
        timesheetApprovalsQueryParams(toValue(status), historyDays, toValue(since))
    );
    return useQuery({
        queryKey: computed(() => [TIMESHEET_APPROVALS_KEY, organizationId.value, queries.value]),
        queryFn: () =>
            api.getTimesheetApprovals({
                params: { organization: organizationId.value! },
                queries: queries.value,
            }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value,
        staleTime: 1000 * 30,
    });
}

export function useTimesheetApprovalEntriesQuery(
    memberId: MaybeRefOrGetter<string>,
    start: MaybeRefOrGetter<string>,
    end: MaybeRefOrGetter<string>,
    enabled: MaybeRefOrGetter<boolean>
) {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => [
            TIMESHEET_APPROVALS_KEY,
            'entries',
            organizationId.value,
            toValue(memberId),
            toValue(start),
            toValue(end),
        ]),
        queryFn: () =>
            api.getTimesheetApprovalEntries({
                params: { organization: organizationId.value! },
                queries: {
                    member_id: toValue(memberId),
                    start: toValue(start),
                    end: toValue(end),
                },
            }),
        select: (response) => response.data,
        enabled: () => !!organizationId.value && toValue(enabled),
        staleTime: 1000 * 60,
    });
}

export function useTimesheetReview() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_APPROVALS_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_SUMMARY_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_DAYS_KEY] });
    }

    const approve = useMutation({
        mutationFn: (dayIds: string[]) =>
            handleApiRequestNotifications(
                () =>
                    api.approveTimesheetDays(
                        { day_ids: dayIds },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                dayIds.length === 1 ? 'Day approved' : `${dayIds.length} days approved`,
                'Failed to approve'
            ),
        onSettled: invalidate,
    });

    const sendBack = useMutation({
        mutationFn: ({ dayIds, comment }: { dayIds: string[]; comment: string | null }) =>
            handleApiRequestNotifications(
                () =>
                    api.returnTimesheetDays(
                        { day_ids: dayIds, comment },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                dayIds.length === 1 ? 'Day returned' : `${dayIds.length} days returned`,
                'Failed to return'
            ),
        onSettled: invalidate,
    });

    const reopen = useMutation({
        mutationFn: ({ dayIds, comment }: { dayIds: string[]; comment: string | null }) =>
            handleApiRequestNotifications(
                () =>
                    api.reopenTimesheetDays(
                        { day_ids: dayIds, comment },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                dayIds.length === 1 ? 'Day reopened' : `${dayIds.length} days reopened`,
                'Failed to reopen'
            ),
        onSettled: invalidate,
    });

    return { approve, sendBack, reopen };
}

export interface TimesheetWeekGroup {
    key: string;
    memberId: string;
    memberName: string;
    weekStart: string;
    weekEnd: string;
    days: TimesheetDay[];
    trackedSeconds: number;
}

/** Monday (YYYY-MM-DD) of the week of a date (YYYY-MM-DD); approvals are grouped Monday to Sunday */
export function mondayOf(date: string): string {
    const day = new Date(`${date}T00:00:00Z`);
    const offset = (day.getUTCDay() + 6) % 7;
    day.setUTCDate(day.getUTCDate() - offset);
    return day.toISOString().slice(0, 10);
}

function addDays(date: string, days: number): string {
    const day = new Date(`${date}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() + days);
    return day.toISOString().slice(0, 10);
}

/**
 * Groups days by person and week, oldest week first, then by name
 */
export function groupTimesheetDays(days: TimesheetDay[]): TimesheetWeekGroup[] {
    const groups = new Map<string, TimesheetWeekGroup>();
    for (const day of days) {
        const weekStart = mondayOf(day.date);
        const key = `${day.member_id}:${weekStart}`;
        let group = groups.get(key);
        if (!group) {
            group = {
                key,
                memberId: day.member_id,
                memberName: day.member_name,
                weekStart,
                weekEnd: addDays(weekStart, 6),
                days: [],
                trackedSeconds: 0,
            };
            groups.set(key, group);
        }
        group.days.push(day);
        group.trackedSeconds += day.tracked_seconds;
    }
    const sorted = [...groups.values()];
    for (const group of sorted) {
        group.days.sort((a, b) => a.date.localeCompare(b.date));
    }
    return sorted.sort(
        (a, b) => a.weekStart.localeCompare(b.weekStart) || a.memberName.localeCompare(b.memberName)
    );
}
