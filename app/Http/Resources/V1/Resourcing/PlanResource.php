<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Models\Member;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Dto\Resourcing\WeekCapacityDto;
use App\Service\Dto\Resourcing\WeekLoadDto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use stdClass;

/**
 * The plan of a project for the visible weeks: lines, capacity and load of the planned people, and tracked time.
 *
 * @property Project $resource
 */
class PlanResource extends BaseResource
{
    /**
     * @param  Collection<int, ProjectAllocation>  $lines
     * @param  list<string>  $weekKeys  Visible weeks
     * @param  list<Member>  $members  Planned members
     * @param  array<string, array<string, WeekCapacityDto>>  $capacities
     * @param  array<string, array<string, WeekLoadDto>>  $loads
     * @param  array<string, array<string, int>>  $actuals  Tracked seconds on the project, keyed by member ID, then by week key
     * @param  array<string, int|null>  $billRates  Keyed by allocation ID
     */
    public function __construct(
        Project $resource,
        private readonly Collection $lines,
        private readonly array $weekKeys,
        private readonly array $members,
        private readonly array $capacities,
        private readonly array $loads,
        private readonly array $actuals,
        private readonly ?PlanVersion $latestVersion,
        private readonly bool $showCosts,
        private readonly array $billRates,
    ) {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lines = (new PlanLineCollection($this->lines, $this->showCosts, $this->billRates))->toArray($request);

        $members = [];
        foreach ($this->members as $member) {
            $weeks = [];
            foreach ($this->weekKeys as $weekKey) {
                $capacity = $this->capacities[$member->getKey()][$weekKey] ?? null;
                $load = $this->loads[$member->getKey()][$weekKey] ?? null;
                $weeks[$weekKey] = [
                    /** Available seconds after leave, holidays and the availability window */
                    'capacity_seconds' => $capacity !== null ? $capacity->seconds : 0,
                    /** Working days of the member in the week */
                    'working_days' => $capacity !== null ? $capacity->workingDays : 0,
                    /** Working days left after leave, holidays and the availability window */
                    'available_days' => $capacity !== null ? $capacity->availableDays : 0,
                    /** Working days on leave */
                    'leave_days' => $capacity !== null ? $capacity->leaveDays : 0,
                    /** Working days that are organization holidays (FTE only) */
                    'holiday_days' => $capacity !== null ? $capacity->holidayDays : 0,
                    /** Firm planned seconds over all projects */
                    'firm_seconds' => $load !== null ? $load->firmSeconds : 0,
                    /** Tentative planned seconds over all projects */
                    'tentative_seconds' => $load !== null ? $load->tentativeSeconds : 0,
                    /** Tracked seconds that are not covered by a plan line (other projects without a line, or no project) */
                    'unplanned_actual_seconds' => $load !== null ? $load->unplannedActualSeconds : 0,
                ];
            }
            $members[] = [
                'member_id' => $member->getKey(),
                'name' => $member->user->name,
                'is_placeholder' => $member->user->is_placeholder,
                'employment_type' => $member->employment_type->value,
                'weeks' => $this->asObject($weeks),
            ];
        }

        $actuals = [];
        $totalSeconds = 0;
        $totalBillable = 0;
        $totalCost = 0;
        foreach ($this->lines as $line) {
            $lineTotal = (int) $line->weeks->sum('seconds');
            $totalSeconds += $lineTotal;
            if ($this->showCosts) {
                $billRate = $this->billRates[$line->getKey()] ?? null;
                $costRate = $line->member?->cost_rate;
                $totalBillable += $billRate === null ? 0 : (int) round($lineTotal * $billRate / 3600);
                $totalCost += $costRate === null ? 0 : (int) round($lineTotal * $costRate / 3600);
            }
            if ($line->member_id === null) {
                continue;
            }
            $weeks = $this->actuals[$line->member_id] ?? [];
            $actuals[] = [
                'allocation_id' => $line->getKey(),
                'member_id' => $line->member_id,
                'total_seconds' => array_sum($weeks),
                'weeks' => $this->asObject($weeks),
            ];
        }

        $totals = [
            /** Planned seconds of all visible lines */
            'planned_seconds' => $totalSeconds,
        ];
        if ($this->showCosts) {
            /** Billable amount of all visible lines in cents */
            $totals['planned_billable'] = $totalBillable;
            /** Cost of all visible lines in cents */
            $totals['planned_cost'] = $totalCost;
        }

        $latestVersion = null;
        if ($this->latestVersion !== null) {
            $latestVersion = [
                'id' => $this->latestVersion->id,
                'number' => $this->latestVersion->number,
                'kind' => $this->latestVersion->kind->value,
                'reason' => $this->latestVersion->reason,
                'client_signoff' => $this->latestVersion->client_signoff->value,
                'total_seconds' => $this->latestVersion->total_seconds,
                'created_at' => $this->formatDateTime($this->latestVersion->created_at),
            ];
            if ($this->showCosts) {
                $latestVersion['total_billable'] = $this->latestVersion->total_billable;
                $latestVersion['total_cost'] = $this->latestVersion->total_cost;
            }
        }

        return [
            /** Plan fields of the project */
            'project' => (new PlanProjectResource($this->resource))->toArray($request),
            /** Visible weeks (mondays, Y-m-d) */
            'weeks' => $this->weekKeys,
            /** Lines of the plan with all their planned weeks. Members with only resourcing:view:own see only their own line. */
            'lines' => $lines,
            /** Capacity and load of every planned member in the visible weeks */
            'members' => $members,
            /** Tracked seconds on the project per line in the visible weeks (lines of a person only), grouped by ISO week in the timezone of the member */
            'actuals' => $actuals,
            /** Totals of the visible lines */
            'totals' => $totals,
            /** Latest saved version of the plan, null before approval */
            'latest_version' => $latestVersion,
            /** Number of unsaved changes since the latest version (filled by task R6, null until then) */
            'unsaved_change_count' => null,
        ];
    }

    /**
     * An empty array would be serialized as a JSON list, maps keyed by week have to be objects.
     *
     * @param  array<string, mixed>  $map
     * @return array<string, mixed>|stdClass
     */
    private function asObject(array $map): array|stdClass
    {
        return count($map) === 0 ? new stdClass : $map;
    }
}
