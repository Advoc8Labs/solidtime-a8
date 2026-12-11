<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Enums\PlanStatus;
use App\Models\Member;
use App\Models\ProjectAllocation;
use App\Service\Dto\Resourcing\MyPlanDto;
use App\Service\Dto\Resourcing\MyPlanLineDto;
use App\Service\Dto\Resourcing\MyPlanWeekDto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The plan of one member for one week: planned, tracked and left time per plan line, and the weeks coming up.
 * Used by the "My plan" dashboard card and the timer project picker. Never contains money.
 */
class MyPlanService
{
    /**
     * Number of weeks after the week that are part of "coming up".
     */
    public const int COMING_UP_WEEKS = 4;

    public function __construct(
        private readonly CapacityService $capacityService,
        private readonly LoadService $loadService,
    ) {}

    /**
     * Needs a fixed number of queries, independent of the number of lines.
     *
     * @param  string  $weekKey  Monday of the week (Y-m-d)
     */
    public function forMember(Member $member, string $weekKey): MyPlanDto
    {
        $weekKeys = [$weekKey];
        $monday = Carbon::parse($weekKey, 'UTC');
        for ($i = 1; $i <= self::COMING_UP_WEEKS; $i++) {
            $weekKeys[] = $monday->copy()->addWeeks($i)->format(WeekService::DATE_FORMAT);
        }

        $planned = $this->plannedSeconds($member, $weekKeys[0], $weekKeys[count($weekKeys) - 1]);
        $capacities = $this->capacityService->capacitiesFor([$member], $weekKeys)[$member->getKey()] ?? [];

        $lines = [];
        $loggedOnLines = 0;
        $loggedTotal = 0;
        $thisWeek = $planned[$weekKey] ?? [];
        $logged = $this->loadService->actualSecondsByProject([$member], [$weekKey])[$member->getKey()] ?? [];
        foreach ($logged as $weeks) {
            $loggedTotal += $weeks[$weekKey] ?? 0;
        }
        if (count($thisWeek) > 0) {
            $allocations = ProjectAllocation::query()
                ->whereIn('id', array_keys($thisWeek))
                ->with(['project.client'])
                ->get();
            foreach ($allocations as $allocation) {
                $project = $allocation->project;
                $loggedSeconds = $logged[$project->getKey()][$weekKey] ?? 0;
                $loggedOnLines += $loggedSeconds;
                $lines[] = new MyPlanLineDto(
                    $allocation->getKey(),
                    $project->getKey(),
                    $project->name,
                    $project->color,
                    $project->client?->name,
                    $thisWeek[$allocation->getKey()],
                    $loggedSeconds,
                    $allocation->is_tentative || $project->plan_status === PlanStatus::Estimate,
                );
            }
        }
        usort($lines, function (MyPlanLineDto $a, MyPlanLineDto $b): int {
            return [$b->leftSeconds(), $b->plannedSeconds, $a->projectName, $a->allocationId]
                <=> [$a->leftSeconds(), $a->plannedSeconds, $b->projectName, $b->allocationId];
        });

        $comingUp = [];
        foreach (array_slice($weekKeys, 1) as $comingWeekKey) {
            $comingUp[] = new MyPlanWeekDto(
                $comingWeekKey,
                array_sum($planned[$comingWeekKey] ?? []),
                isset($capacities[$comingWeekKey]) ? $capacities[$comingWeekKey]->seconds : 0,
            );
        }

        return new MyPlanDto(
            $weekKey,
            isset($capacities[$weekKey]) ? $capacities[$weekKey]->seconds : 0,
            $lines,
            max(0, $loggedTotal - $loggedOnLines),
            $comingUp,
        );
    }

    /**
     * Planned seconds of the member's lines per week, in one query.
     *
     * @return array<string, array<string, int>> Keyed by week key, then by allocation ID; only weeks and lines with time
     */
    private function plannedSeconds(Member $member, string $firstWeek, string $lastWeek): array
    {
        $rows = DB::table('allocation_weeks')
            ->join('project_allocations', 'project_allocations.id', '=', 'allocation_weeks.allocation_id')
            ->where('project_allocations.member_id', '=', $member->getKey())
            ->where('project_allocations.organization_id', '=', $member->organization_id)
            ->where('allocation_weeks.week_start', '>=', $firstWeek)
            ->where('allocation_weeks.week_start', '<=', $lastWeek)
            ->where('allocation_weeks.seconds', '>', 0)
            ->selectRaw(
                'allocation_weeks.allocation_id as allocation_id,'.
                ' to_char(allocation_weeks.week_start, \'YYYY-MM-DD\') as week_key,'.
                ' allocation_weeks.seconds as seconds'
            )
            ->get();

        $result = [];
        foreach ($rows as $row) {
            /** @var object{allocation_id: string, week_key: string, seconds: int|string} $row */
            $result[$row->week_key][$row->allocation_id] = (int) $row->seconds;
        }

        return $result;
    }
}
