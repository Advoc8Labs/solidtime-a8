<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

/**
 * Load of one member in one ISO week, over all projects.
 */
readonly class WeekLoadDto
{
    /**
     * @param  int  $firmSeconds  Planned seconds on lines that are not tentative
     * @param  int  $tentativeSeconds  Planned seconds on tentative lines, or on projects whose plan is an estimate (D7)
     * @param  int  $unplannedActualSeconds  Tracked seconds on projects without a plan line for the member, or without a project (D11)
     */
    public function __construct(
        public int $firmSeconds,
        public int $tentativeSeconds,
        public int $unplannedActualSeconds,
    ) {}
}
