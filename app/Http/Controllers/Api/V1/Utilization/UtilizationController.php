<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Utilization;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Utilization\UtilizationIndexRequest;
use App\Http\Requests\V1\Utilization\UtilizationMemberShowRequest;
use App\Http\Requests\V1\Utilization\UtilizationSummaryMemberRequest;
use App\Http\Requests\V1\Utilization\UtilizationSummaryRequest;
use App\Http\Resources\V1\Utilization\UtilizationMemberResource;
use App\Http\Resources\V1\Utilization\UtilizationReportResource;
use App\Http\Resources\V1\Utilization\UtilizationSummaryMemberResource;
use App\Http\Resources\V1\Utilization\UtilizationSummaryResource;
use App\Models\Member;
use App\Models\Organization;
use App\Service\Dto\Utilization\UtilizationFiltersDto;
use App\Service\TimezoneService;
use App\Service\Utilization\UtilizationService;
use App\Service\Utilization\UtilizationSummaryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

class UtilizationController extends Controller
{
    /**
     * Get utilization report
     *
     * Billable utilization per person per month: capacity, target, planned (firm, internal, tentative) and tracked
     * (billable, non-billable, internal) time, utilization, variance against the target, contract cap usage, flags and
     * plan accuracy, plus totals per month. Default months: 3 months before to 2 months after the current month.
     * Needs utilization:view:all, or utilization:view:own with member_id set to the current member.
     * Money is only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getUtilizationReport
     */
    public function index(
        Organization $organization,
        UtilizationIndexRequest $request,
        UtilizationService $utilizationService,
        TimezoneService $timezoneService,
    ): UtilizationReportResource {
        $memberId = $request->getMemberId();
        if (! $this->hasPermission($organization, 'utilization:view:all')) {
            $this->checkPermission($organization, 'utilization:view:own');
            if ($memberId === null || $memberId !== $this->member($organization)->getKey()) {
                throw new AuthorizationException;
            }
        }

        $viewer = $this->member($organization);
        $viewer->setRelation('user', $this->user());
        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));
        [$from, $to] = $this->monthRange($request, $today);

        $report = $utilizationService->report(
            $organization,
            $viewer,
            $from,
            $to,
            new UtilizationFiltersDto(
                department: $request->getDepartment(),
                type: $request->getType(),
                memberId: $memberId,
                includePlaceholders: $request->getIncludePlaceholders(),
            ),
            $this->hasPermission($organization, 'resourcing:view-costs'),
            $today,
        );

        return new UtilizationReportResource($report);
    }

    /**
     * Get utilization of a member
     *
     * One person in one month (default: the current month): the person, the month figures, planned and tracked time
     * per project (with whether the person has a plan line on it), and the time without a project.
     * Needs utilization:view:all, or utilization:view:own for the current member.
     * Money is only included with the resourcing:view-costs permission.
     *
     * @throws AuthorizationException
     *
     * @operationId getMemberUtilization
     */
    public function showMember(
        Organization $organization,
        Member $member,
        UtilizationMemberShowRequest $request,
        UtilizationService $utilizationService,
        TimezoneService $timezoneService,
    ): UtilizationMemberResource {
        if ($member->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Member does not belong to organization');
        }
        if (! $this->hasPermission($organization, 'utilization:view:all')) {
            $this->checkPermission($organization, 'utilization:view:own');
            if ($member->getKey() !== $this->member($organization)->getKey()) {
                throw new AuthorizationException;
            }
        }

        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));
        $month = $request->getMonth() ?? $today->format('Y-m');

        $detail = $utilizationService->memberDetail(
            $organization,
            $member,
            $month,
            $this->hasPermission($organization, 'resourcing:view-costs'),
            $today,
        );

        return new UtilizationMemberResource($detail);
    }

    /**
     * Get department utilization
     *
     * A8: one row per person for one month or quarter: capacity, billable, non-billable (including internal) and
     * internal time, utilization against the target with the variance in points and a band (green at or above the
     * target, amber up to utilization_amber_points under it, red further under), plus totals. Months after the
     * current month do not count. Filter by department and employment type. Needs utilization:view:all, or
     * utilization:view:own with member_id set to the current member. Money is only included with resourcing:view-costs.
     *
     * @throws AuthorizationException
     *
     * @operationId getUtilizationSummary
     */
    public function summary(
        Organization $organization,
        UtilizationSummaryRequest $request,
        UtilizationSummaryService $summaryService,
        TimezoneService $timezoneService,
    ): UtilizationSummaryResource {
        $memberId = $request->getMemberId();
        if (! $this->hasPermission($organization, 'utilization:view:all')) {
            $this->checkPermission($organization, 'utilization:view:own');
            if ($memberId === null || $memberId !== $this->member($organization)->getKey()) {
                throw new AuthorizationException;
            }
        }

        $viewer = $this->member($organization);
        $viewer->setRelation('user', $this->user());
        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));
        $period = $request->getPeriod() ?? $today->format('Y-m');

        $summary = $summaryService->summary(
            $organization,
            $viewer,
            $period,
            new UtilizationFiltersDto(
                department: $request->getDepartment(),
                type: $request->getType(),
                memberId: $memberId,
                includePlaceholders: $request->getIncludePlaceholders(),
            ),
            $this->hasPermission($organization, 'resourcing:view-costs'),
            $today,
        );

        return new UtilizationSummaryResource($organization, $summary);
    }

    /**
     * Get hours by project of a member
     *
     * A8: the drill-down of the department utilization: planned (firm) and tracked billable, non-billable and internal
     * time per project of one person for one month or quarter, time without a project as one row.
     * Needs utilization:view:all, or utilization:view:own for the current member.
     *
     * @throws AuthorizationException
     *
     * @operationId getUtilizationSummaryMember
     */
    public function summaryMember(
        Organization $organization,
        Member $member,
        UtilizationSummaryMemberRequest $request,
        UtilizationSummaryService $summaryService,
        TimezoneService $timezoneService,
    ): UtilizationSummaryMemberResource {
        if ($member->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Member does not belong to organization');
        }
        if (! $this->hasPermission($organization, 'utilization:view:all')) {
            $this->checkPermission($organization, 'utilization:view:own');
            if ($member->getKey() !== $this->member($organization)->getKey()) {
                throw new AuthorizationException;
            }
        }

        $today = Carbon::now($timezoneService->getTimezoneFromUser($this->user()));
        $period = $request->getPeriod() ?? $today->format('Y-m');

        return new UtilizationSummaryMemberResource(
            $member,
            $period,
            $summaryService->periodType($period),
            $summaryService->memberProjects($organization, $member, $period, $today),
        );
    }

    /**
     * Months of the report: the requested range, by default 3 months before to 2 months after the current month.
     * A missing end follows the start (and the other way round) if the default would be on the wrong side, and the
     * range is cut to at most 24 months after the start.
     *
     * @return array{0: string, 1: string}
     */
    private function monthRange(UtilizationIndexRequest $request, Carbon $today): array
    {
        $currentMonth = $today->copy()->startOfMonth();
        $from = $request->getFrom();
        $to = $request->getTo();
        if ($from === null) {
            $from = $currentMonth->copy()->subMonthsNoOverflow(UtilizationIndexRequest::DEFAULT_MONTHS_BEFORE)->format('Y-m');
            if ($to !== null && $to < $from) {
                $from = Carbon::parse($to.'-01', 'UTC')->subMonthsNoOverflow(UtilizationIndexRequest::DEFAULT_MONTHS_BEFORE + UtilizationIndexRequest::DEFAULT_MONTHS_AFTER)->format('Y-m');
            }
        }
        if ($to === null) {
            $to = $currentMonth->copy()->addMonthsNoOverflow(UtilizationIndexRequest::DEFAULT_MONTHS_AFTER)->format('Y-m');
            if ($to < $from) {
                $to = Carbon::parse($from.'-01', 'UTC')->addMonthsNoOverflow(UtilizationIndexRequest::DEFAULT_MONTHS_BEFORE + UtilizationIndexRequest::DEFAULT_MONTHS_AFTER)->format('Y-m');
            }
        }
        $latest = Carbon::parse($from.'-01', 'UTC')->addMonthsNoOverflow(UtilizationIndexRequest::MAX_MONTHS_AFTER_FROM)->format('Y-m');
        if ($to > $latest) {
            $to = $latest;
        }

        return [$from, $to];
    }
}
