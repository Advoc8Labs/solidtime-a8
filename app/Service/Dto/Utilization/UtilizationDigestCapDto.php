<?php

declare(strict_types=1);

namespace App\Service\Dto\Utilization;

/**
 * A person whose contract cap is nearly used up or exceeded in the current month.
 */
readonly class UtilizationDigestCapDto
{
    /**
     * @param  int  $capSeconds  Contract cap
     * @param  string  $period  month or contract
     * @param  int  $usedSeconds  Used part of the cap (tracked or planned, see the report)
     * @param  int  $usedPercent  Used ÷ cap in percent
     * @param  bool  $isOver  More than the cap is used
     */
    public function __construct(
        public string $memberId,
        public string $name,
        public int $capSeconds,
        public string $period,
        public int $usedSeconds,
        public int $usedPercent,
        public bool $isOver,
    ) {}
}
