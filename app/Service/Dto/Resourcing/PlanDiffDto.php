<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * Difference between two snapshots of a plan (an older and a newer one).
 */
readonly class PlanDiffDto
{
    /**
     * @param  list<PlanLineDiffDto>  $lines  Lines that were added, removed or changed. Lines of the newer snapshot first, in its order, then the removed lines.
     * @param  int  $addedCount  Number of lines that are only in the newer snapshot
     * @param  int  $removedCount  Number of lines that are only in the older snapshot
     * @param  int  $changedCount  Number of lines in both snapshots that differ
     * @param  int  $totalSecondsBefore  Planned seconds of all lines of the older snapshot
     * @param  int  $totalSecondsAfter  Planned seconds of all lines of the newer snapshot
     */
    public function __construct(
        public array $lines,
        public int $addedCount,
        public int $removedCount,
        public int $changedCount,
        public int $totalSecondsBefore,
        public int $totalSecondsAfter,
    ) {}

    /**
     * Number of changes: changed lines plus added lines plus removed lines.
     */
    public function changeCount(): int
    {
        return $this->addedCount + $this->removedCount + $this->changedCount;
    }

    public function totalSecondsDelta(): int
    {
        return $this->totalSecondsAfter - $this->totalSecondsBefore;
    }
}
