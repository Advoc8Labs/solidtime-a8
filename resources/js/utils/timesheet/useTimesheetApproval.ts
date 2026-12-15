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
import { getDayJsInstance, getLocalizedDayJs } from '@/packages/ui/src/utils/time';

export const TIMESHEET_DAYS_KEY = 'timesheetDays';
export const TIMESHEET_SUMMARY_KEY = 'timesheetSummary';
export const TIMESHEET_APPROVALS_KEY = 'timesheetApprovals';

export const timesheetDayStatusLabels: Record<TimesheetDayStatus, string> = {
    submitted: 'Submitted',
    approved: 'Approved',
    returned: 'Returned',
};

/** The employee's action on an approved day; used for the same wording everywhere */
export const ASK_TO_REOPEN = 'Ask to reopen';

/** Submitted and approved days are locked until the approver returns them */
export function isTimesheetDayLocked(day: TimesheetDay | undefined): boolean {
    return day !== undefined && day.status !== 'returned';
}

export function lockedReason(day: TimesheetDay): string {
    return day.status === 'approved'
        ? `This day is approved. To make changes, ask your approver to reopen it (Submit timesheet → ${ASK_TO_REOPEN}).`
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
                `${ASK_TO_REOPEN} failed`
            ),
        onSettled: invalidate,
    });

    return { submit, withdraw, requestReopen };
}

/**
 * Days the current member can review. Pending days are all returned; approved and returned
 * days only for the last `historyDays` days.
 */
export function useTimesheetApprovalsQuery(
    status: MaybeRefOrGetter<TimesheetDayStatus>,
    historyDays = 56
) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const queries = computed(() => {
        const value = toValue(status);
        if (value === 'submitted') {
            return { status: value };
        }
        const start = new Date();
        start.setDate(start.getDate() - historyDays);
        return { status: value, start: start.toISOString().slice(0, 10) };
    });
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

/**
 * A8: approved days whose member asked to reopen them, however old. The Approved tab lists them first.
 */
export function useTimesheetReopenRequestsQuery() {
    const organizationId = computed(() => getCurrentOrganizationId());
    return useQuery({
        queryKey: computed(() => [
            TIMESHEET_APPROVALS_KEY,
            organizationId.value,
            'reopen_requested',
        ]),
        queryFn: () =>
            api.getTimesheetApprovals({
                params: { organization: organizationId.value! },
                queries: { status: 'approved', reopen_requested: 'true' },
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

export function dayCountLabel(count: number): string {
    return count === 1 ? '1 day' : `${count} days`;
}

/** A8: what approving does, shown before the approver clicks */
export function approveHint(memberName: string, dayCount = 2): string {
    return dayCount === 1
        ? `Locks this day and notifies ${memberName}. You can reopen it later from the Approved tab.`
        : `Locks these days and notifies ${memberName}. You can reopen them later from the Approved tab.`;
}

export function useTimesheetReview() {
    const queryClient = useQueryClient();
    const { handleApiRequestNotifications, addNotification } = useNotificationsStore();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_APPROVALS_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_SUMMARY_KEY] });
        queryClient.invalidateQueries({ queryKey: [TIMESHEET_DAYS_KEY] });
    }

    // A8: puts days the approver just approved back to submitted (no email), for the Undo on the toast
    const undoApprove = useMutation({
        mutationFn: (dayIds: string[]) =>
            handleApiRequestNotifications(
                () =>
                    api.undoApproveTimesheetDays(
                        { day_ids: dayIds },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                undefined,
                'Failed to undo the approval'
            ),
        onSuccess: (response, dayIds) => {
            const undone = response.data.length;
            if (undone === 0) {
                addNotification(
                    'error',
                    'Too late to undo',
                    'Reopen the days from the Approved tab instead.'
                );
            } else {
                addNotification(
                    'success',
                    undone === dayIds.length
                        ? 'Approval undone'
                        : `Approval undone for ${dayCountLabel(undone)}`
                );
            }
        },
        onSettled: invalidate,
    });

    const approve = useMutation({
        mutationFn: (dayIds: string[]) =>
            handleApiRequestNotifications(
                () =>
                    api.approveTimesheetDays(
                        { day_ids: dayIds },
                        { params: { organization: getCurrentOrganizationId()! } }
                    ),
                undefined,
                'Failed to approve'
            ),
        onSuccess: (response) => {
            // Undo exactly the days this call approved (others may have been skipped)
            const approvedIds = response.data.map((day) => day.id);
            if (approvedIds.length === 0) {
                addNotification('success', 'Nothing to approve');
                return;
            }
            addNotification(
                'success',
                approvedIds.length === 1 ? 'Day approved' : `${approvedIds.length} days approved`,
                undefined,
                { label: 'Undo', onClick: () => undoApprove.mutate(approvedIds) }
            );
        },
        onSettled: invalidate,
    });

    const sendBack = useMutation({
        mutationFn: ({ dayIds, comment }: { dayIds: string[]; comment: string }) =>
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

    return { approve, undoApprove, sendBack, reopen };
}

export interface TimesheetWeekGroup {
    key: string;
    memberId: string;
    memberName: string;
    weekStart: string;
    weekEnd: string;
    days: TimesheetDay[];
    trackedSeconds: number;
    /** A8: the member asked to reopen at least one of the days */
    reopenRequested: boolean;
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
 * Groups days by person and week, then sorts the weeks: oldest first (`asc`, the queue of pending days)
 * or newest first (`desc`, the approved and returned history), then by name. With `reopenRequestsFirst`,
 * weeks with an open reopen request come before the others.
 */
export function groupTimesheetDays(
    days: TimesheetDay[],
    order: 'asc' | 'desc' = 'asc',
    reopenRequestsFirst = false
): TimesheetWeekGroup[] {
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
                reopenRequested: false,
            };
            groups.set(key, group);
        }
        group.days.push(day);
        group.trackedSeconds += day.tracked_seconds;
        if (day.reopen_requested_at) {
            group.reopenRequested = true;
        }
    }
    const sorted = [...groups.values()];
    for (const group of sorted) {
        group.days.sort((a, b) => a.date.localeCompare(b.date));
    }
    const direction = order === 'asc' ? 1 : -1;
    return sorted.sort(
        (a, b) =>
            (reopenRequestsFirst ? Number(b.reopenRequested) - Number(a.reopenRequested) : 0) ||
            direction * a.weekStart.localeCompare(b.weekStart) ||
            a.memberName.localeCompare(b.memberName)
    );
}

/** Days of the list and extra days (e.g. open reopen requests), each day once */
export function mergeTimesheetDays(days: TimesheetDay[], extra: TimesheetDay[]): TimesheetDay[] {
    const ids = new Set(days.map((day) => day.id));
    return [...days, ...extra.filter((day) => !ids.has(day.id))];
}

/** The people that appear in the days, by name, for the person filter */
export function peopleInTimesheetDays(days: TimesheetDay[]): { id: string; name: string }[] {
    const people = new Map<string, string>();
    for (const day of days) {
        people.set(day.member_id, day.member_name);
    }
    return [...people.entries()]
        .map(([id, name]) => ({ id, name }))
        .sort((a, b) => a.name.localeCompare(b.name));
}

/** Date of a review, as "12 Dec" (with the year when it is not this year), in the user's timezone */
export function formatReviewDate(
    timestamp: string,
    now: string = new Date().toISOString()
): string {
    const date = getLocalizedDayJs(timestamp);
    return date.format(date.year() === getDayJsInstance()(now).year() ? 'D MMM' : 'D MMM YYYY');
}

/**
 * A8: the details behind a status badge, e.g. "Approved by Jo on 12 Dec", or null when there are none
 */
export function timesheetDayStatusHint(
    day: TimesheetDay,
    formatDate: (timestamp: string) => string = formatReviewDate
): string | null {
    if (day.status === 'submitted') {
        return day.submitted_at ? `Submitted on ${formatDate(day.submitted_at)}` : null;
    }
    const label = timesheetDayStatusLabels[day.status];
    const by = day.reviewed_by_name ? ` by ${day.reviewed_by_name}` : '';
    const on = day.reviewed_at ? ` on ${formatDate(day.reviewed_at)}` : '';
    const comment = day.status === 'returned' && day.comment ? `: “${day.comment}”` : '';
    if (!by && !on && !comment) {
        return null;
    }
    return `${label}${by}${on}${comment}`;
}
