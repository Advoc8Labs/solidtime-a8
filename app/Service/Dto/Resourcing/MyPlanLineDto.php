<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * One plan line of the current member in one week, with the time they tracked on its project that week.
 */
readonly class MyPlanLineDto
{
    /**
     * @param  string  $allocationId  ID of the plan line
     * @param  string  $projectId  Project of the line
     * @param  string  $projectName  Name of the project
     * @param  string  $projectColor  Color of the project
     * @param  string|null  $clientName  Name of the client of the project, null without client
     * @param  int  $plannedSeconds  Planned seconds of the line in the week
     * @param  int  $loggedSeconds  Tracked seconds of the member on the project in the week (D5)
     * @param  bool  $isTentative  Whether the line counts as tentative: marked as tentative, or the plan is an estimate (D7)
     */
    public function __construct(
        public string $allocationId,
        public string $projectId,
        public string $projectName,
        public string $projectColor,
        public ?string $clientName,
        public int $plannedSeconds,
        public int $loggedSeconds,
        public bool $isTentative,
    ) {}

    /**
     * Planned seconds that are not tracked yet, never negative.
     */
    public function leftSeconds(): int
    {
        return max(0, $this->plannedSeconds - $this->loggedSeconds);
    }
}
