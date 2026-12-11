<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Models\PlanVersion;
use App\Service\Dto\Resourcing\PlanDiffDto;
use App\Service\Resourcing\PlanVersionService;
use Illuminate\Http\Request;
use stdClass;

/**
 * A saved plan version with its snapshot and its differences to the previous version (or to the live plan).
 * Money fields are only part of the response for members with the resourcing:view-costs permission.
 *
 * @property PlanVersion $resource
 *
 * @phpstan-import-type SnapshotLine from PlanVersionService
 */
class PlanVersionDetailResource extends PlanVersionResource
{
    /**
     * @param  list<SnapshotLine>  $snapshot  Normalized snapshot of the version
     * @param  string  $comparedTo  previous or live
     * @param  array<string, string>  $memberNames  Names of the members of the lines, keyed by member ID
     */
    public function __construct(
        PlanVersion $resource,
        bool $showCosts,
        private readonly array $snapshot,
        private readonly ?PlanVersion $previousVersion,
        private readonly string $comparedTo,
        private readonly PlanDiffDto $diff,
        private readonly array $memberNames,
    ) {
        parent::__construct($resource, $showCosts);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lines = [];
        foreach ($this->snapshot as $line) {
            $lines[] = [
                /** ID of the plan line */
                'id' => $line['id'],
                /** ID of the member, null for a role-only line */
                'member_id' => $line['member_id'],
                /** Name of the member, null for a role-only line or a member that was removed */
                'member_name' => $line['member_id'] === null ? null : ($this->memberNames[$line['member_id']] ?? null),
                /** Role of the line */
                'role_label' => $line['role_label'],
                /** Whether the line was marked as tentative */
                'is_tentative' => $line['is_tentative'],
                /** Free text note */
                'note' => $line['note'],
                /** Position of the line in the plan */
                'sort_order' => $line['sort_order'],
                /** Sum of the planned seconds of all weeks */
                'total_seconds' => array_sum($line['weeks']),
                /** Planned seconds per week, keyed by monday (Y-m-d), sorted. Weeks without planned time are not listed. */
                'weeks' => count($line['weeks']) === 0 ? new stdClass : $line['weeks'],
            ];
        }

        return [
            ...parent::toArray($request),
            /** The version before this one, null for the baseline */
            'previous_version' => $this->previousVersion === null ? null : [
                'id' => $this->previousVersion->id,
                'number' => $this->previousVersion->number,
            ],
            /** What the diff compares this version to: previous (the previous version, or an empty plan for the baseline) or live (the current plan) */
            'compared_to' => $this->comparedTo,
            /** All lines of the plan when the version was saved */
            'lines' => $lines,
            /** Differences from the previous version (or an empty plan) to this version, or from this version to the live plan */
            'diff' => (new PlanDiffResource($this->diff, $this->memberNames))->toArray($request),
        ];
    }
}
