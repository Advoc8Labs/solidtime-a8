<?php

declare(strict_types=1);

namespace App\Service\Timesheet;

use App\Enums\TimeEntryType;
use App\Enums\TimesheetDayStatus;
use App\Exceptions\Api\TimesheetDayHasRunningTimeEntryApiException;
use App\Exceptions\Api\TimesheetDayLockedApiException;
use App\Models\Member;
use App\Models\TimeEntry;
use App\Models\TimesheetDay;
use App\Service\TimezoneService;
use Carbon\CarbonTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Submitting, approving and returning days of a member's timesheet, and the lock on submitted and approved days.
 *
 * A day is a calendar date (Y-m-d) in the timezone of the member's user. A time entry belongs to the day its start falls on.
 */
class TimesheetService
{
    /**
     * A8: how long after approving an approver can still undo the approval (back to submitted, without an email)
     */
    public const int UNDO_APPROVAL_MINUTES = 15;

    public function __construct(
        private readonly TimezoneService $timezoneService,
    ) {}

    public function timezone(Member $member): CarbonTimeZone
    {
        $member->loadMissing('user');

        return $this->timezoneService->getTimezoneFromUser($member->user);
    }

    /**
     * The date (Y-m-d) of a moment in the member's timezone
     */
    public function localDate(Member $member, Carbon $moment): string
    {
        return $moment->copy()->setTimezone($this->timezone($member))->toDateString();
    }

    /**
     * Start (included) and end (excluded) of a local date, in UTC
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function dayRangeUtc(Member $member, string $date): array
    {
        $start = Carbon::createFromFormat('Y-m-d H:i:s', $date.' 00:00:00', $this->timezone($member));
        if ($start === null) {
            throw new \InvalidArgumentException('Invalid date: '.$date);
        }

        return [$start->copy()->utc(), $start->copy()->addDay()->utc()];
    }

    /**
     * Tracked work time per date, breaks not included. A running entry counts until now.
     *
     * @param  array<int, string>  $dates
     * @return array<string, int>
     */
    public function trackedSecondsByDate(Member $member, array $dates): array
    {
        $result = array_fill_keys($dates, 0);
        if ($dates === []) {
            return $result;
        }
        sort($dates);
        [$from] = $this->dayRangeUtc($member, $dates[0]);
        [, $to] = $this->dayRangeUtc($member, $dates[count($dates) - 1]);

        $now = Carbon::now();
        $entries = TimeEntry::query()
            ->where('member_id', $member->getKey())
            ->where('organization_id', $member->organization_id)
            ->where('type', '!=', TimeEntryType::Break->value)
            ->where('start', '>=', $from)
            ->where('start', '<', $to)
            ->get(['start', 'end']);

        foreach ($entries as $entry) {
            $date = $this->localDate($member, $entry->start);
            if (! array_key_exists($date, $result)) {
                continue;
            }
            $end = $entry->end ?? $now;
            $result[$date] += max(0, (int) $entry->start->diffInSeconds($end));
        }

        return $result;
    }

    /**
     * Timesheet days of the member between the two dates (both included)
     *
     * @return Collection<int, TimesheetDay>
     */
    public function days(Member $member, string $from, string $to): Collection
    {
        return TimesheetDay::query()
            ->where('member_id', $member->getKey())
            ->where('date', '>=', $from)
            ->where('date', '<=', $to)
            ->orderBy('date')
            ->with(['reviewedBy.user'])
            ->get();
    }

    /**
     * Submits the dates for approval. Dates that are already submitted or approved are left as they are.
     *
     * @param  array<int, string>  $dates
     * @return Collection<int, TimesheetDay> The days that were submitted by this call
     *
     * @throws TimesheetDayHasRunningTimeEntryApiException
     */
    public function submit(Member $member, array $dates): Collection
    {
        $dates = array_values(array_unique($dates));
        sort($dates);

        $running = TimeEntry::query()
            ->where('member_id', $member->getKey())
            ->whereNull('end')
            ->first(['start']);
        if ($running !== null && in_array($this->localDate($member, $running->start), $dates, true)) {
            throw new TimesheetDayHasRunningTimeEntryApiException;
        }

        $tracked = $this->trackedSecondsByDate($member, $dates);
        $now = Carbon::now();

        return DB::transaction(function () use ($member, $dates, $tracked, $now): Collection {
            $existing = [];
            $rows = TimesheetDay::query()
                ->where('member_id', $member->getKey())
                ->whereIn('date', $dates)
                ->lockForUpdate()
                ->get();
            foreach ($rows as $row) {
                $existing[$row->date->toDateString()] = $row;
            }

            $submitted = new Collection;
            foreach ($dates as $date) {
                $day = $existing[$date] ?? null;
                if ($day !== null && $day->status->isLocked()) {
                    continue;
                }
                $day ??= new TimesheetDay;
                $day->organization_id = $member->organization_id;
                $day->member_id = $member->getKey();
                $day->date = Carbon::parse($date);
                $day->status = TimesheetDayStatus::Submitted;
                $day->tracked_seconds = $tracked[$date] ?? 0;
                $day->submitted_at = $now;
                $day->reviewed_at = null;
                $day->reviewed_by_member_id = null;
                $day->comment = null;
                $this->clearReopenRequest($day);
                $day->save();
                $submitted->push($day);
            }

            return $submitted;
        });
    }

    /**
     * Takes submitted dates back to draft. Approved dates can only be reopened by an approver.
     *
     * @param  array<int, string>  $dates
     * @return Collection<int, TimesheetDay> The days that were withdrawn (deleted)
     */
    public function withdraw(Member $member, array $dates): Collection
    {
        $days = TimesheetDay::query()
            ->where('member_id', $member->getKey())
            ->whereIn('date', $dates)
            ->where('status', TimesheetDayStatus::Submitted->value)
            ->orderBy('date')
            ->get();
        foreach ($days as $day) {
            // Delete one by one, so the audit log has an entry per day
            $day->delete();
        }

        return $days;
    }

    /**
     * Approved days of the member among the dates
     *
     * @param  array<int, string>  $dates
     * @return Collection<int, TimesheetDay>
     */
    public function approvedDays(Member $member, array $dates): Collection
    {
        return TimesheetDay::query()
            ->where('member_id', $member->getKey())
            ->whereIn('date', $dates)
            ->where('status', TimesheetDayStatus::Approved->value)
            ->orderBy('date')
            ->get();
    }

    /**
     * Approves submitted days. Days in another status are skipped.
     *
     * @param  Collection<int, TimesheetDay>  $days
     * @return Collection<int, TimesheetDay> The approved days
     */
    public function approve(Member $reviewer, Collection $days): Collection
    {
        $approved = new Collection;
        foreach ($days as $day) {
            if ($day->status !== TimesheetDayStatus::Submitted) {
                continue;
            }
            $day->status = TimesheetDayStatus::Approved;
            $day->reviewed_at = Carbon::now();
            $day->reviewed_by_member_id = $reviewer->getKey();
            $day->comment = null;
            $this->clearReopenRequest($day);
            $day->save();
            $approved->push($day);
        }

        return $approved;
    }

    /**
     * A8: takes back an approval the reviewer just made: the days go back to submitted, as they were before.
     * Only days the reviewer approved in the last UNDO_APPROVAL_MINUTES minutes; others are skipped
     * (an older approval is reopened instead, which hands the day back to its member).
     *
     * @param  Collection<int, TimesheetDay>  $days
     * @return Collection<int, TimesheetDay> The days that are submitted again
     */
    public function undoApproval(Member $reviewer, Collection $days): Collection
    {
        $since = Carbon::now()->subMinutes(self::UNDO_APPROVAL_MINUTES);
        $undone = new Collection;
        foreach ($days as $day) {
            if ($day->status !== TimesheetDayStatus::Approved
                || $day->reviewed_by_member_id !== $reviewer->getKey()
                || $day->reviewed_at === null
                || $day->reviewed_at->lt($since)) {
                continue;
            }
            $day->status = TimesheetDayStatus::Submitted;
            $day->reviewed_at = null;
            $day->reviewed_by_member_id = null;
            $day->comment = null;
            $this->clearReopenRequest($day);
            $day->save();
            $undone->push($day);
        }

        return $undone;
    }

    /**
     * A8: remembers on approved days that their member asked to reopen them, with the member's message.
     * A new request replaces an older one. The days stay approved.
     *
     * @param  Collection<int, TimesheetDay>  $days  Approved days of one member
     * @return Collection<int, TimesheetDay>
     */
    public function requestReopen(Collection $days, ?string $message): Collection
    {
        $now = Carbon::now();
        foreach ($days as $day) {
            if ($day->status !== TimesheetDayStatus::Approved) {
                continue;
            }
            $day->reopen_requested_at = $now;
            $day->reopen_request_message = $message;
            $day->save();
        }

        return $days;
    }

    /**
     * A8: a reopen request is answered once the day is reopened, returned, submitted or approved again
     */
    private function clearReopenRequest(TimesheetDay $day): void
    {
        $day->reopen_requested_at = null;
        $day->reopen_request_message = null;
    }

    /**
     * Sends submitted or approved days back to the member, who can then edit and submit them again.
     *
     * @param  Collection<int, TimesheetDay>  $days
     * @return Collection<int, TimesheetDay> The returned days
     */
    public function returnDays(Member $reviewer, Collection $days, ?string $comment): Collection
    {
        $returned = new Collection;
        foreach ($days as $day) {
            if (! $day->status->isLocked()) {
                continue;
            }
            $day->status = TimesheetDayStatus::Returned;
            $day->reviewed_at = Carbon::now();
            $day->reviewed_by_member_id = $reviewer->getKey();
            $day->comment = $comment;
            $this->clearReopenRequest($day);
            $day->save();
            $returned->push($day);
        }

        return $returned;
    }

    /**
     * Reopens approved days: they go back to the member as returned, so the member can edit them and submit again.
     * Days that are not approved are skipped.
     *
     * @param  Collection<int, TimesheetDay>  $days
     * @return Collection<int, TimesheetDay> The reopened days
     */
    public function reopen(Member $reviewer, Collection $days, ?string $comment): Collection
    {
        return $this->returnDays(
            $reviewer,
            $days->filter(fn (TimesheetDay $day): bool => $day->status === TimesheetDayStatus::Approved)->values(),
            $comment
        );
    }

    /**
     * Whether the reviewer may approve and return the member's days. Nobody reviews their own days.
     */
    public function canReview(Member $reviewer, Member $member, bool $canReviewAll): bool
    {
        if ($reviewer->getKey() === $member->getKey() || $reviewer->organization_id !== $member->organization_id) {
            return false;
        }

        return $canReviewAll || $member->timesheet_approver_member_id === $reviewer->getKey();
    }

    /**
     * Whether the member has at least one person whose timesheet they approve
     */
    public function isApprover(Member $member): bool
    {
        return Member::query()
            ->where('organization_id', $member->organization_id)
            ->where('timesheet_approver_member_id', $member->getKey())
            ->exists();
    }

    /**
     * Whether the day the moment falls on is submitted or approved
     */
    public function isLockedAt(Member $member, Carbon $moment): bool
    {
        return TimesheetDay::query()
            ->where('member_id', $member->getKey())
            ->where('date', $this->localDate($member, $moment))
            ->whereIn('status', [TimesheetDayStatus::Submitted->value, TimesheetDayStatus::Approved->value])
            ->exists();
    }

    /**
     * Whether the time entry is on a submitted or approved day of its member
     */
    public function isTimeEntryLocked(TimeEntry $timeEntry): bool
    {
        $timeEntry->loadMissing('member');

        return $this->isLockedAt($timeEntry->member, $timeEntry->start);
    }

    /**
     * Throws if one of the moments falls on a submitted or approved day of the member
     *
     * @throws TimesheetDayLockedApiException
     */
    public function assertUnlocked(Member $member, Carbon ...$moments): void
    {
        foreach ($moments as $moment) {
            if ($this->isLockedAt($member, $moment)) {
                throw new TimesheetDayLockedApiException;
            }
        }
    }
}
