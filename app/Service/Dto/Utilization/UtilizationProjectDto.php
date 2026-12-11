<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * Planned and tracked time of a person on one project in one month.
 */
readonly class UtilizationProjectDto
{
    /**
     * @param  bool  $onPlan  Whether the person has a plan line on the project
     */
    public function __construct(
        public string $projectId,
        public string $name,
        public string $color,
        public ?string $clientName,
        public bool $isInternal,
        public bool $isBillable,
        public int $plannedFirmSeconds,
        public int $plannedTentativeSeconds,
        public int $actualBillableSeconds,
        public int $actualNonBillableSeconds,
        public int $actualInternalSeconds,
        public bool $onPlan,
    ) {}

    public function totalSeconds(): int
    {
        return $this->plannedFirmSeconds + $this->plannedTentativeSeconds
            + $this->actualBillableSeconds + $this->actualNonBillableSeconds + $this->actualInternalSeconds;
    }
}
