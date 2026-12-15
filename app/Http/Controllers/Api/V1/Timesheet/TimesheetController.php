<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Timesheet;

use App\Enums\TimesheetDayStatus;
use App\Exceptions\Api\TimesheetDayHasRunningTimeEntryApiException;
use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Timesheet\TimesheetDatesRequest;
use App\Http\Requests\V1\Timesheet\TimesheetDayIndexRequest;
use App\Http\Requests\V1\Timesheet\TimesheetReopenRequest;
use App\Http\Resources\V1\Timesheet\MyTimesheetResource;
use App\Http\Resources\V1\Timesheet\TimesheetSummaryResource;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimesheetDay;
use App\Notifications\Timesheet\TimesheetReopenRequestedNotification;
use App\Notifications\Timesheet\TimesheetSubmittedNotification;
use App\Notifications\Timesheet\TimesheetWithdrawnNotification;
use App\Service\Dto\Timesheet\MyTimesheetDto;
use App\Service\Dto\Timesheet\TimesheetSummaryDto;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The current member's own timesheet: submitting days for approval and taking them back.
 */
class TimesheetController extends Controller
{
    /**
     * Get my timesheet days
     *
     * The submitted, approved and returned days of the current member between two dates, and who approves them.
     * Days that are not in the list are drafts.
     *
     * @throws AuthorizationException
     *
     * @operationId getMyTimesheetDays
     */
    public function index(Organization $organization, TimesheetDayIndexRequest $request, TimesheetService $timesheetService): MyTimesheetResource
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);

        return $this->overview($member, $request->getStart(), $request->getEnd(), $timesheetService);
    }

    /**
     * Get my timesheet summary
     *
     * Who approves the current member's timesheet, and whether the current member approves timesheets of others,
     * with the number of days waiting for their review.
     *
     * @throws AuthorizationException
     *
     * @operationId getMyTimesheetSummary
     */
    public function summary(Organization $organization, TimesheetService $timesheetService): TimesheetSummaryResource
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);
        $member->loadMissing('timesheetApprover.user');
        $canApproveAll = $this->hasPermission($organization, 'timesheets:approve:all');

        $pending = TimesheetDay::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('status', TimesheetDayStatus::Submitted->value)
            ->where('member_id', '!=', $member->getKey())
            ->when(! $canApproveAll, function ($query) use ($member): void {
                $query->whereHas('member', function ($query) use ($member): void {
                    $query->where('timesheet_approver_member_id', $member->getKey());
                });
            })
            ->count();

        return new TimesheetSummaryResource(new TimesheetSummaryDto(
            approverName: $member->timesheetApprover?->user->name,
            isApprover: $timesheetService->isApprover($member),
            canApproveAll: $canApproveAll,
            pendingReviewCount: $pending,
        ));
    }

    /**
     * Submit timesheet days
     *
     * Submits days of the current member for approval. Submitted days are locked: their time entries can not be created,
     * changed or deleted until the day is withdrawn or returned. Days that are already submitted or approved are left as they are.
     * The approver is notified.
     *
     * @throws AuthorizationException
     * @throws TimesheetDayHasRunningTimeEntryApiException
     *
     * @operationId submitTimesheetDays
     */
    public function submit(Organization $organization, TimesheetDatesRequest $request, TimesheetService $timesheetService): MyTimesheetResource
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);
        $dates = $request->getDates();

        $submitted = $timesheetService->submit($member, $dates);

        $approver = $member->timesheetApprover?->user;
        if ($submitted->isNotEmpty() && $approver !== null && ! $approver->is_placeholder) {
            $approver->notify(new TimesheetSubmittedNotification(
                organizationId: $organization->getKey(),
                memberName: $member->user->name,
                dates: $submitted->map(fn (TimesheetDay $day): string => $day->date->toDateString())->values()->all(),
                trackedSeconds: (int) $submitted->sum('tracked_seconds'),
            ));
        }

        return $this->overview($member, min($dates), max($dates), $timesheetService);
    }

    /**
     * Withdraw timesheet days
     *
     * Takes submitted days of the current member back to draft, so they can be edited again.
     * Approved days can not be withdrawn: the approver has to reopen them. The approver is notified in the app.
     *
     * @throws AuthorizationException
     *
     * @operationId withdrawTimesheetDays
     */
    public function withdraw(Organization $organization, TimesheetDatesRequest $request, TimesheetService $timesheetService): MyTimesheetResource
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);
        $dates = $request->getDates();

        $withdrawn = $timesheetService->withdraw($member, $dates);

        $approver = $member->timesheetApprover?->user;
        if ($withdrawn->isNotEmpty() && $approver !== null && ! $approver->is_placeholder) {
            $approver->notify(new TimesheetWithdrawnNotification(
                organizationId: $organization->getKey(),
                memberName: $member->user->name,
                dates: $withdrawn->map(fn (TimesheetDay $day): string => $day->date->toDateString())->values()->all(),
            ));
        }

        return $this->overview($member, min($dates), max($dates), $timesheetService);
    }

    /**
     * Ask to reopen approved timesheet days
     *
     * Asks the approver of the current member to reopen approved days, with an optional message. Dates that are not
     * approved are ignored. Goes to the organization owner when the member has no approver.
     * The days stay approved until the approver reopens them; until then they carry the request (`reopen_requested_at`,
     * `reopen_request_message`), which the approver sees in their list.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     *
     * @operationId requestTimesheetReopen
     */
    public function requestReopen(Organization $organization, TimesheetReopenRequest $request, TimesheetService $timesheetService): MyTimesheetResource
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);
        $dates = $request->getDates();

        $approved = $timesheetService->approvedDays($member, $dates);
        if ($approved->isEmpty()) {
            throw ValidationException::withMessages([
                'dates' => [__('None of these days are approved.')],
            ]);
        }

        $member->loadMissing('timesheetApprover.user', 'user');
        $recipient = $member->timesheetApprover?->user;
        if ($recipient === null) {
            $organization->loadMissing('owner');
            $recipient = $organization->owner;
        }
        if ($recipient->getKey() === $member->user_id) {
            throw ValidationException::withMessages([
                'dates' => [__('Nobody else approves your timesheet. Ask an admin to set your approver.')],
            ]);
        }
        // A8: the approver sees the open request on the days, not only in the email
        $timesheetService->requestReopen($approved, $request->getMessage());
        if (! $recipient->is_placeholder) {
            $recipient->notify(new TimesheetReopenRequestedNotification(
                organizationId: $organization->getKey(),
                memberName: $member->user->name,
                dates: $approved->map(fn (TimesheetDay $day): string => $day->date->toDateString())->values()->all(),
                message: $request->getMessage(),
                memberId: $member->getKey(),
            ));
        }

        return $this->overview($member, min($dates), max($dates), $timesheetService);
    }

    private function overview(Member $member, string $from, string $to, TimesheetService $timesheetService): MyTimesheetResource
    {
        $member->loadMissing('timesheetApprover.user', 'user');
        $days = $timesheetService->days($member, $from, $to);
        $days->each(fn (TimesheetDay $day) => $day->setRelation('member', $member));

        return new MyTimesheetResource(new MyTimesheetDto(
            approverMemberId: $member->timesheet_approver_member_id,
            approverName: $member->timesheetApprover?->user->name,
            days: $days,
        ));
    }
}
