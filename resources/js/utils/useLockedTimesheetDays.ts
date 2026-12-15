/**
 * A8: which of the shown days are submitted or approved on the Timesheet, so the Time page and the
 * Calendar can show them read-only instead of failing on save. One request per visible range, on the
 * same cache key as the Timesheet's own query, so submitting or withdrawing there refreshes it here.
 */
import { useQuery } from '@tanstack/vue-query';
import { computed, type MaybeRefOrGetter, toValue } from 'vue';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canSubmitTimesheet } from '@/utils/permissions';
import { TIMESHEET_DAYS_KEY } from '@/utils/timesheet/useTimesheetApproval';
import {
    lockedDaysFrom,
    timesheetDaysRange,
    type LockedDayStatus,
} from '@/packages/ui/src/TimeEntry/timeEntryActions';

/** @param dates local days (YYYY-MM-DD) on screen; only the earliest and latest matter */
export function useLockedTimesheetDays(dates: MaybeRefOrGetter<string[]>) {
    const organizationId = computed(() => getCurrentOrganizationId());
    const range = computed(() => timesheetDaysRange(toValue(dates)));

    const { data } = useQuery({
        queryKey: computed(() => [
            TIMESHEET_DAYS_KEY,
            organizationId.value,
            range.value?.start,
            range.value?.end,
        ]),
        queryFn: () =>
            api.getMyTimesheetDays({
                params: { organization: organizationId.value! },
                queries: range.value!,
            }),
        select: (response) => lockedDaysFrom(response.data.days),
        enabled: () => !!organizationId.value && range.value !== null && canSubmitTimesheet(),
        staleTime: 1000 * 30,
    });

    return computed<Record<string, LockedDayStatus>>(() => data.value ?? {});
}
