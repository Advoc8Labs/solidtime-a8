<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\Resourcing\PlanDiffDto;
use App\Service\Dto\Resourcing\PlanLineDiffDto;
use App\Service\Resourcing\PlanVersionService;
use Illuminate\Http\Request;
use stdClass;

/**
 * Differences between two states of a plan: lines added, removed and changed, with the change per week.
 *
 * @property PlanDiffDto $resource
 *
 * @phpstan-import-type SnapshotLine from PlanVersionService
 */
class PlanDiffResource extends BaseResource
{
    /**
     * @param  array<string, string>  $memberNames  Names of the members of the lines, keyed by member ID
     */
    public function __construct(
        PlanDiffDto $resource,
        private readonly array $memberNames,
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
        $lines = [];
        foreach ($this->resource->lines as $line) {
            $lines[] = $this->line($line);
        }

        return [
            /** Number of changes: changed lines plus added lines plus removed lines */
            'change_count' => $this->resource->changeCount(),
            /** Number of lines that were added */
            'added_count' => $this->resource->addedCount,
            /** Number of lines that were removed */
            'removed_count' => $this->resource->removedCount,
            /** Number of lines that were changed */
            'changed_count' => $this->resource->changedCount,
            /** Planned seconds of all lines before */
            'total_seconds_before' => $this->resource->totalSecondsBefore,
            /** Planned seconds of all lines after */
            'total_seconds_after' => $this->resource->totalSecondsAfter,
            /** Change of the planned seconds of all lines */
            'total_seconds_delta' => $this->resource->totalSecondsDelta(),
            /** Lines that were added, removed or changed */
            'lines' => $lines,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(PlanLineDiffDto $line): array
    {
        $current = $line->after ?? $line->before;

        return [
            /** ID of the plan line */
            'id' => $line->id,
            /** added, removed or changed */
            'change' => $line->change,
            /** Member of the line (after the change, or before it for a removed line), null for a role-only line */
            'member_id' => $current['member_id'] ?? null,
            /** Name of the member, null for a role-only line or a member that was removed */
            'member_name' => $this->memberName($current['member_id'] ?? null),
            /** Role of the line */
            'role_label' => $current['role_label'] ?? null,
            /** Fields that differ: member_id, role_label, is_tentative, note, weeks */
            'changed_fields' => $line->changedFields,
            /** Planned seconds of the line before */
            'seconds_before' => $line->secondsBefore,
            /** Planned seconds of the line after */
            'seconds_after' => $line->secondsAfter,
            /** Change of the planned seconds of the line */
            'seconds_delta' => $line->secondsDelta(),
            /** Change of the planned seconds per week (after minus before), keyed by monday (Y-m-d), weeks without change are left out */
            'weeks' => count($line->weekDeltas) === 0 ? new stdClass : $line->weekDeltas,
            /** The line before the change, null if it was added */
            'before' => $this->fields($line->before),
            /** The line after the change, null if it was removed */
            'after' => $this->fields($line->after),
        ];
    }

    /**
     * @param  SnapshotLine|null  $line
     * @return array<string, string|bool|null>|null
     */
    private function fields(?array $line): ?array
    {
        if ($line === null) {
            return null;
        }

        return [
            'member_id' => $line['member_id'],
            'member_name' => $this->memberName($line['member_id']),
            'role_label' => $line['role_label'],
            'is_tentative' => $line['is_tentative'],
            'note' => $line['note'],
        ];
    }

    private function memberName(?string $memberId): ?string
    {
        return $memberId === null ? null : ($this->memberNames[$memberId] ?? null);
    }
}
