<?php

declare(strict_types=1);

namespace App\Service;

use App\Enums\EmploymentType;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * A8: sets the resourcing and utilization settings of members, one or many at once (the bulk-edit table and the bulk
 * REST endpoint). A changed billable rate applies to new time entries; with $updateExistingTimeEntries it also updates
 * the billable rate of the member's existing time entries (the REST endpoints default to false, the admin panel keeps
 * re-pricing).
 *
 * Changes are keyed by field: employment_type, department, weekly_capacity (seconds), utilization_target (percent),
 * billable_rate (cents), cost_rate (cents), timesheet_approver_member_id. A missing key leaves the field as it is.
 * The caller validates the values and the permissions (cost_rate, billable_rate).
 *
 * @phpstan-type MemberSettings array{
 *     employment_type?: EmploymentType|string,
 *     department?: string|null,
 *     weekly_capacity?: int|null,
 *     utilization_target?: int|null,
 *     billable_rate?: int|null,
 *     cost_rate?: int|null,
 *     timesheet_approver_member_id?: string|null,
 * }
 */
class MemberSettingsService
{
    /** Fields that can be set */
    public const array FIELDS = [
        'employment_type',
        'department',
        'weekly_capacity',
        'utilization_target',
        'billable_rate',
        'cost_rate',
        'timesheet_approver_member_id',
    ];

    public function __construct(
        private readonly BillableRateService $billableRateService,
    ) {}

    /**
     * Applies the changes to one member and saves it.
     *
     * @param  MemberSettings  $changes
     * @param  bool  $updateExistingTimeEntries  Whether a changed billable rate also re-prices existing time entries
     * @return bool Whether something changed
     */
    public function apply(Member $member, array $changes, bool $updateExistingTimeEntries = true): bool
    {
        $oldBillableRate = $member->billable_rate;

        if (array_key_exists('employment_type', $changes)) {
            $type = $changes['employment_type'];
            $member->employment_type = $type instanceof EmploymentType ? $type : EmploymentType::from($type);
        }
        if (array_key_exists('department', $changes)) {
            $department = $changes['department'] !== null ? trim($changes['department']) : null;
            $member->department = $department === '' ? null : $department;
        }
        if (array_key_exists('weekly_capacity', $changes)) {
            $member->weekly_capacity = $changes['weekly_capacity'];
        }
        if (array_key_exists('utilization_target', $changes)) {
            $member->utilization_target = $changes['utilization_target'];
        }
        if (array_key_exists('billable_rate', $changes)) {
            // 0 means no rate, like the member update endpoint
            $member->billable_rate = $changes['billable_rate'] !== null && $changes['billable_rate'] !== 0 ? $changes['billable_rate'] : null;
        }
        if (array_key_exists('cost_rate', $changes)) {
            $member->cost_rate = $changes['cost_rate'];
        }
        if (array_key_exists('timesheet_approver_member_id', $changes)) {
            $member->timesheet_approver_member_id = $changes['timesheet_approver_member_id'];
        }

        if (! $member->isDirty()) {
            return false;
        }
        $member->save();

        if ($oldBillableRate !== $member->billable_rate && $updateExistingTimeEntries) {
            $this->billableRateService->updateTimeEntriesBillableRateForMember($member);
        }

        return true;
    }

    /**
     * Applies changes to many members in one transaction: all of them are saved, or none.
     *
     * @param  array<string, MemberSettings>  $changesByMemberId
     * @param  iterable<Member>  $members  The members of the keys
     * @param  bool  $updateExistingTimeEntries  Whether a changed billable rate also re-prices existing time entries
     * @return int Number of members that changed
     */
    public function applyMany(iterable $members, array $changesByMemberId, bool $updateExistingTimeEntries = true): int
    {
        return DB::transaction(function () use ($members, $changesByMemberId, $updateExistingTimeEntries): int {
            $changed = 0;
            foreach ($members as $member) {
                $changes = $changesByMemberId[$member->getKey()] ?? null;
                if ($changes !== null && $this->apply($member, $changes, $updateExistingTimeEntries)) {
                    $changed++;
                }
            }

            return $changed;
        });
    }
}
