<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Timesheet;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Timesheet\TimesheetApprovalDecisionRequest;
use App\Http\Requests\V1\Timesheet\TimesheetApprovalEntriesRequest;
use App\Http\Requests\V1\Timesheet\TimesheetApprovalIndexRequest;
use App\Http\Resources\V1\Timesheet\TimesheetDayCollection;
use App\Http\Resources\V1\Timesheet\TimesheetReviewEntryCollection;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\TimesheetDay;
use App\Notifications\Timesheet\TimesheetReviewedNotification;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reviewing other members' timesheets. A member can review the people they are set as approver for.
 * Members with `timesheets:approve:all` (owner, admin) can review everybody. Nobody reviews their own days.
 */
class TimesheetApprovalController extends Controller
{
    /**
     * Get timesheet days to review
     *
     * Days of the people the current member can review, by status (default: submitted, waiting for review), oldest first.
     *
     * @throws AuthorizationException
     *
     * @operationId getTimesheetApprovals
     */
    public function index(Organization $organization, TimesheetApprovalIndexRequest $request, TimesheetService $timesheetService): TimesheetDayCollection
    {
        $reviewer = $this->reviewer($organization, $timesheetService);
        $canReviewAll = $this->hasPermission($organization, 'timesheets:approve:all');

        $days = TimesheetDay::query()
            ->whereBelongsTo($organization, 'organization')
            ->where('status', $request->getStatus()->value)
            ->where('member_id', '!=', $reviewer->getKey())
            ->when(! $canReviewAll, function (Builder $query) use ($reviewer): void {
                $query->whereHas('member', function (Builder $query) use ($reviewer): void {
                    $query->where('timesheet_approver_member_id', $reviewer->getKey());
                });
            })
            ->when($request->getMemberId() !== null, fn (Builder $query) => $query->where('member_id', $request->getMemberId()))
            ->when($request->getStart() !== null, fn (Builder $query) => $query->where('date', '>=', $request->getStart()))
            ->when($request->getEnd() !== null, fn (Builder $query) => $query->where('date', '<=', $request->getEnd()))
            ->with(['member.user', 'reviewedBy.user'])
            ->orderBy('date')
            ->orderBy('member_id')
            ->limit(500)
            ->get();

        return new TimesheetDayCollection($days);
    }

    /**
     * Get time entries to review
     *
     * Time entries of a member between two days (in the member's timezone), for reviewing their timesheet.
     * Only for members the current member can review. Contains no money.
     *
     * @throws AuthorizationException
     *
     * @operationId getTimesheetApprovalEntries
     */
    public function entries(Organization $organization, TimesheetApprovalEntriesRequest $request, TimesheetService $timesheetService): TimesheetReviewEntryCollection
    {
        $reviewer = $this->reviewer($organization, $timesheetService);
        /** @var Member|null $member */
        $member = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($request->getMemberId())
            ->first();
        if ($member === null || ! $timesheetService->canReview($reviewer, $member, $this->hasPermission($organization, 'timesheets:approve:all'))) {
            throw new AuthorizationException;
        }

        [$from] = $timesheetService->dayRangeUtc($member, $request->getStart());
        [, $to] = $timesheetService->dayRangeUtc($member, $request->getEnd());
        $entries = TimeEntry::query()
            ->where('member_id', $member->getKey())
            ->whereBelongsTo($organization, 'organization')
            ->where('start', '>=', $from)
            ->where('start', '<', $to)
            ->with(['project', 'task'])
            ->orderBy('start')
            ->limit(1000)
            ->get();

        return new TimesheetReviewEntryCollection($entries);
    }

    /**
     * Approve timesheet days
     *
     * Approves submitted days. Days that are not submitted are skipped. All days have to belong to people the current member can review.
     * The members are notified in the app.
     *
     * @throws AuthorizationException
     *
     * @operationId approveTimesheetDays
     */
    public function approve(Organization $organization, TimesheetApprovalDecisionRequest $request, TimesheetService $timesheetService): TimesheetDayCollection
    {
        $reviewer = $this->reviewer($organization, $timesheetService);
        $days = $this->reviewableDays($organization, $reviewer, $request->getDayIds(), $timesheetService);

        $approved = $timesheetService->approve($reviewer, $days);
        $this->notifyMembers($organization, $reviewer, $approved, true, null);

        $approved->load('reviewedBy.user');

        return new TimesheetDayCollection($approved);
    }

    /**
     * Return timesheet days
     *
     * Sends submitted or approved days back to their member with an optional comment. The member can then edit the days and submit them again.
     * Returning approved days reopens them. The members are notified in the app and by email.
     *
     * @throws AuthorizationException
     *
     * @operationId returnTimesheetDays
     */
    public function sendBack(Organization $organization, TimesheetApprovalDecisionRequest $request, TimesheetService $timesheetService): TimesheetDayCollection
    {
        $reviewer = $this->reviewer($organization, $timesheetService);
        $days = $this->reviewableDays($organization, $reviewer, $request->getDayIds(), $timesheetService);

        $returned = $timesheetService->returnDays($reviewer, $days, $request->getComment());
        $this->notifyMembers($organization, $reviewer, $returned, false, $request->getComment());

        $returned->load('reviewedBy.user');

        return new TimesheetDayCollection($returned);
    }

    /**
     * Reopen approved timesheet days
     *
     * Reopens approved days so their member can edit them and submit them again, with an optional comment.
     * Days that are not approved are skipped. The members are notified in the app and by email.
     *
     * @throws AuthorizationException
     *
     * @operationId reopenTimesheetDays
     */
    public function reopen(Organization $organization, TimesheetApprovalDecisionRequest $request, TimesheetService $timesheetService): TimesheetDayCollection
    {
        $reviewer = $this->reviewer($organization, $timesheetService);
        $days = $this->reviewableDays($organization, $reviewer, $request->getDayIds(), $timesheetService);

        $reopened = $timesheetService->reopen($reviewer, $days, $request->getComment());
        $this->notifyMembers($organization, $reviewer, $reopened, false, $request->getComment(), true);

        $reopened->load('reviewedBy.user');

        return new TimesheetDayCollection($reopened);
    }

    /**
     * The current member, if they review timesheets at all
     *
     * @throws AuthorizationException
     */
    private function reviewer(Organization $organization, TimesheetService $timesheetService): Member
    {
        $this->checkPermission($organization, 'timesheets:submit');
        $member = $this->member($organization);
        if (! $this->hasPermission($organization, 'timesheets:approve:all') && ! $timesheetService->isApprover($member)) {
            throw new AuthorizationException;
        }

        return $member;
    }

    /**
     * @param  array<int, string>  $ids
     * @return Collection<int, TimesheetDay>
     *
     * @throws AuthorizationException
     */
    private function reviewableDays(Organization $organization, Member $reviewer, array $ids, TimesheetService $timesheetService): Collection
    {
        $days = TimesheetDay::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', $ids)
            ->with(['member.user'])
            ->orderBy('date')
            ->get();
        $canReviewAll = $this->hasPermission($organization, 'timesheets:approve:all');
        if ($days->count() !== count($ids)) {
            throw new AuthorizationException;
        }
        foreach ($days as $day) {
            if (! $timesheetService->canReview($reviewer, $day->member, $canReviewAll)) {
                throw new AuthorizationException;
            }
        }

        return $days;
    }

    /**
     * @param  Collection<int, TimesheetDay>  $days
     */
    private function notifyMembers(Organization $organization, Member $reviewer, Collection $days, bool $approved, ?string $comment, bool $reopened = false): void
    {
        $reviewer->loadMissing('user');
        foreach ($days->groupBy('member_id') as $memberDays) {
            /** @var TimesheetDay $first */
            $first = $memberDays->first();
            $user = $first->member->user;
            if ($user->is_placeholder) {
                continue;
            }
            $user->notify(new TimesheetReviewedNotification(
                organizationId: $organization->getKey(),
                reviewerName: $reviewer->user->name,
                dates: $memberDays->map(fn (TimesheetDay $day): string => $day->date->toDateString())->values()->all(),
                approved: $approved,
                comment: $comment,
                reopened: $reopened,
            ));
        }
    }
}
