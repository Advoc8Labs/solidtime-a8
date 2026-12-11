<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Service\Resourcing\PlanVersionService;

/**
 * Difference of one plan line between two snapshots of a plan.
 *
 * @phpstan-import-type SnapshotLine from PlanVersionService
 */
readonly class PlanLineDiffDto
{
    public const string ADDED = 'added';

    public const string REMOVED = 'removed';

    public const string CHANGED = 'changed';

    /**
     * @param  string  $id  ID of the plan line
     * @param  string  $change  added, removed or changed
     * @param  SnapshotLine|null  $before  The line in the older snapshot, null if it was added
     * @param  SnapshotLine|null  $after  The line in the newer snapshot, null if it was removed
     * @param  list<string>  $changedFields  Fields that differ: member_id, role_label, is_tentative, note, weeks
     * @param  int  $secondsBefore  Planned seconds of the line in the older snapshot
     * @param  int  $secondsAfter  Planned seconds of the line in the newer snapshot
     * @param  array<string, int>  $weekDeltas  Change of the planned seconds per week (newer minus older), keyed by week key, sorted, weeks without change are left out
     */
    public function __construct(
        public string $id,
        public string $change,
        public ?array $before,
        public ?array $after,
        public array $changedFields,
        public int $secondsBefore,
        public int $secondsAfter,
        public array $weekDeltas,
    ) {}

    public function secondsDelta(): int
    {
        return $this->secondsAfter - $this->secondsBefore;
    }
}
