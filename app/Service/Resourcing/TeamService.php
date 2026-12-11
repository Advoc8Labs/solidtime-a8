<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\PlanStatus;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\ProjectAllocation;
use App\Service\Dto\Resourcing\TeamFiltersDto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The Team view: people × weeks with capacity, firm and tentative load, leave, and the projects behind each week,
 * plus the role-only lines that still need a person. The number of queries does not depend on the number of members,
 * projects or weeks.
 *
 * @phpstan-type TeamProject array{project_id: string, project_name: string, color: string, seconds: int, is_tentative: bool}
 * @phpstan-type TeamWeek array{capacity_seconds: int, firm_seconds: int, tentative_seconds: int, unplanned_actual_seconds: int, leave_days: int, holiday_days: int, projects: list<TeamProject>}
 * @phpstan-type TeamPerson array{member_id: string, name: string, job_title: string|null, department: string|null, employment_type: string, is_placeholder: bool, matches: bool, free_total_seconds: int, weeks: array<string, TeamWeek>}
 * @phpstan-type TeamUnassignedRole array{allocation_id: string, project_id: string, project_name: string, role_label: string|null, weeks: array<string, int>}
 */
class TeamService
{
    public function __construct(
        private readonly CapacityService $capacityService,
        private readonly LoadService $loadService,
    ) {}

    /**
     * People of the organization that pass the filters, sorted most free first (free seconds summed over the weeks,
     * descending, then by name). Search criteria do not remove people, they set "matches".
     *
     * @param  non-empty-list<string>  $weekKeys  Sorted mondays of the weeks (Y-m-d)
     * @return list<TeamPerson>
     */
    public function people(Organization $organization, Member $viewer, array $weekKeys, TeamFiltersDto $filters): array
    {
        $members = $this->members($organization, $viewer, $filters);
        if ($members->isEmpty()) {
            return [];
        }

        $capacities = $this->capacityService->capacitiesFor($members, $weekKeys);
        $loads = $this->loadService->loadFor($members, $weekKeys);
        $projects = $this->projectsPerWeek($members, $weekKeys);
        $roleMatches = $filters->role !== null ? $this->membersWithMatchingRoleLabel($members, $filters->role) : [];

        $people = [];
        foreach ($members as $member) {
            $memberId = $member->getKey();
            $weeks = [];
            $freeTotal = 0;
            $hasFreeTime = true;
            foreach ($weekKeys as $weekKey) {
                $capacity = $capacities[$memberId][$weekKey] ?? null;
                $load = $loads[$memberId][$weekKey] ?? null;
                $capacitySeconds = $capacity !== null ? $capacity->seconds : 0;
                $firmSeconds = $load !== null ? $load->firmSeconds : 0;
                $free = $capacitySeconds - $firmSeconds;
                // An overbooked week does not take free time away from other weeks
                $freeTotal += max(0, $free);
                if ($filters->minFreeSeconds !== null && $free < $filters->minFreeSeconds) {
                    $hasFreeTime = false;
                }
                $weeks[$weekKey] = [
                    'capacity_seconds' => $capacitySeconds,
                    'firm_seconds' => $firmSeconds,
                    'tentative_seconds' => $load !== null ? $load->tentativeSeconds : 0,
                    'unplanned_actual_seconds' => $load !== null ? $load->unplannedActualSeconds : 0,
                    'leave_days' => $capacity !== null ? $capacity->leaveDays : 0,
                    'holiday_days' => $capacity !== null ? $capacity->holidayDays : 0,
                    'projects' => $projects[$memberId][$weekKey] ?? [],
                ];
            }

            $roleMatch = true;
            if ($filters->role !== null) {
                $jobTitle = $member->job_title;
                $roleMatch = isset($roleMatches[$memberId])
                    || ($jobTitle !== null && mb_stripos($jobTitle, $filters->role) !== false);
            }

            $people[] = [
                'member_id' => $memberId,
                'name' => $member->user->name,
                'job_title' => $member->job_title,
                'department' => $member->department,
                'employment_type' => $member->employment_type->value,
                'is_placeholder' => $member->user->is_placeholder,
                'matches' => $roleMatch && $hasFreeTime,
                'free_total_seconds' => $freeTotal,
                'weeks' => $weeks,
            ];
        }

        usort($people, function (array $a, array $b): int {
            if ($a['free_total_seconds'] !== $b['free_total_seconds']) {
                return $b['free_total_seconds'] <=> $a['free_total_seconds'];
            }
            $byName = strcasecmp($a['name'], $b['name']);

            return $byName !== 0 ? $byName : strcmp($a['member_id'], $b['member_id']);
        });

        return $people;
    }

    /**
     * Role-only lines (no person yet) on projects that are not archived, with planned time in the weeks.
     * With the "mine" filter only lines on projects of the viewer. Sorted by their first week, then project name.
     *
     * @param  non-empty-list<string>  $weekKeys  Sorted mondays of the weeks (Y-m-d)
     * @return list<TeamUnassignedRole>
     */
    public function unassignedRoles(Organization $organization, Member $viewer, array $weekKeys, TeamFiltersDto $filters): array
    {
        $firstWeek = $weekKeys[0];
        $lastWeek = $weekKeys[count($weekKeys) - 1];
        $weeksInRange = function (Builder|Relation $query) use ($firstWeek, $lastWeek): void {
            /** @var Builder<AllocationWeek> $query */
            $query->where('week_start', '>=', $firstWeek)
                ->where('week_start', '<=', $lastWeek)
                ->where('seconds', '>', 0);
        };

        $query = ProjectAllocation::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereNull('member_id')
            ->whereHas('project', function (Builder $query): void {
                $query->whereNull('archived_at');
            })
            ->whereHas('weeks', $weeksInRange)
            ->with([
                'project',
                'weeks' => $weeksInRange,
            ]);
        if ($filters->mine) {
            $query->whereIn('project_id', function (QueryBuilder $query) use ($viewer): void {
                $this->projectIdsOfMember($query, $viewer);
            });
        }
        /** @var Collection<int, ProjectAllocation> $lines */
        $lines = $query->get();

        $roles = [];
        foreach ($lines as $line) {
            $weeks = [];
            foreach ($line->weeks as $week) {
                $weeks[$week->week_start->format(WeekService::DATE_FORMAT)] = $week->seconds;
            }
            ksort($weeks);
            $roles[] = [
                'allocation_id' => $line->getKey(),
                'project_id' => $line->project_id,
                'project_name' => $line->project->name,
                'role_label' => $line->role_label,
                'weeks' => $weeks,
            ];
        }

        usort($roles, function (array $a, array $b): int {
            $firstA = array_key_first($a['weeks']) ?? '';
            $firstB = array_key_first($b['weeks']) ?? '';
            if ($firstA !== $firstB) {
                return strcmp($firstA, $firstB);
            }
            $byProject = strcasecmp($a['project_name'], $b['project_name']);

            return $byProject !== 0 ? $byProject : strcmp($a['allocation_id'], $b['allocation_id']);
        });

        return $roles;
    }

    /**
     * Members of the organization that pass the filters, with their user (one query for members, one for users).
     *
     * @return Collection<int, Member>
     */
    private function members(Organization $organization, Member $viewer, TeamFiltersDto $filters): Collection
    {
        $query = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user');
        if (! $filters->includePlaceholders) {
            $query->whereHas('user', function (Builder $query): void {
                $query->where('is_placeholder', '=', false);
            });
        }
        if ($filters->type !== null) {
            $query->where('employment_type', '=', $filters->type->value);
        }
        if ($filters->department !== null) {
            $query->whereRaw('lower(department) = lower(?)', [$filters->department]);
        }
        if ($filters->mine) {
            $query->where(function (Builder $query) use ($viewer): void {
                $query->whereKey($viewer->getKey())
                    ->orWhereIn('id', function (QueryBuilder $query) use ($viewer): void {
                        $query->select('member_id')
                            ->from('project_allocations')
                            ->whereNotNull('member_id')
                            ->whereIn('project_id', function (QueryBuilder $query) use ($viewer): void {
                                $this->projectIdsOfMember($query, $viewer);
                            });
                    });
            });
        }

        return $query->get();
    }

    /**
     * Sub query of the IDs of the projects of a member: projects where they have a plan line or are a project member.
     */
    private function projectIdsOfMember(QueryBuilder $query, Member $member): void
    {
        $query->select('project_id')
            ->from('project_allocations')
            ->where('member_id', '=', $member->getKey())
            ->union(
                DB::table('project_members')
                    ->select('project_id')
                    ->where('member_id', '=', $member->getKey())
            );
    }

    /**
     * Planned seconds per member, week and project, in one query. Sorted by seconds, most first.
     *
     * @param  Collection<int, Member>  $members
     * @param  non-empty-list<string>  $weekKeys
     * @return array<string, array<string, list<TeamProject>>> Keyed by member ID, then by week key
     */
    private function projectsPerWeek(Collection $members, array $weekKeys): array
    {
        $rows = DB::table('allocation_weeks')
            ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
            ->join('projects', 'projects.id', '=', 'project_allocations.project_id')
            ->whereIn('project_allocations.member_id', $members->modelKeys())
            ->where('allocation_weeks.week_start', '>=', $weekKeys[0])
            ->where('allocation_weeks.week_start', '<=', $weekKeys[count($weekKeys) - 1])
            ->where('allocation_weeks.seconds', '>', 0)
            ->selectRaw(
                'project_allocations.member_id as member_id,'.
                ' to_char(allocation_weeks.week_start, \'YYYY-MM-DD\') as week_key,'.
                ' projects.id as project_id,'.
                ' projects.name as project_name,'.
                ' projects.color as color,'.
                ' allocation_weeks.seconds as seconds,'.
                ' (project_allocations.is_tentative or projects.plan_status = ?) as is_tentative',
                [PlanStatus::Estimate->value]
            )
            ->orderByDesc('allocation_weeks.seconds')
            ->orderBy('projects.name')
            ->orderBy('projects.id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{member_id: string, week_key: string, project_id: string, project_name: string, color: string, seconds: int|string, is_tentative: bool|int|string} $row */
            $result[$row->member_id][$row->week_key][] = [
                'project_id' => $row->project_id,
                'project_name' => $row->project_name,
                'color' => $row->color,
                'seconds' => (int) $row->seconds,
                'is_tentative' => $row->is_tentative === true || $row->is_tentative === 1 || $row->is_tentative === '1' || $row->is_tentative === 't',
            ];
        }

        return $result;
    }

    /**
     * Members (of the given ones) that have a plan line whose role label contains the search, case-insensitive.
     *
     * @param  Collection<int, Member>  $members
     * @return array<string, true> Keyed by member ID
     */
    private function membersWithMatchingRoleLabel(Collection $members, string $role): array
    {
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $role).'%';
        $memberIds = DB::table('project_allocations')
            ->whereIn('member_id', $members->modelKeys())
            ->where('role_label', 'ilike', $pattern)
            ->distinct()
            ->pluck('member_id');

        $result = [];
        foreach ($memberIds as $memberId) {
            $result[(string) $memberId] = true;
        }

        return $result;
    }
}
