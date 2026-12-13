<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

/**
 * A8: variance of actual against planned time (or money) and whether it is outside the organization's tolerance
 * (organizations.plan_variance_threshold, ±10% by default). Used by the plan vs actual report and the project Tracking tab.
 */
class PlanVariance
{
    /** Actual is more than the tolerance over the plan */
    public const string STATUS_OVER = 'over';

    /** Actual is more than the tolerance under the plan */
    public const string STATUS_UNDER = 'under';

    /** Actual is within the tolerance of the plan */
    public const string STATUS_ON_TRACK = 'on_track';

    /** Time was tracked, but nothing was planned */
    public const string STATUS_UNPLANNED = 'unplanned';

    /** Nothing was planned and nothing was tracked */
    public const string STATUS_NO_ACTIVITY = 'no_activity';

    /**
     * (actual − planned) ÷ planned in percent with one decimal, null if nothing was planned.
     */
    public static function percent(int $planned, int $actual): ?float
    {
        if ($planned <= 0) {
            return null;
        }

        return round(($actual - $planned) * 100 / $planned, 1);
    }

    /**
     * over, under, on_track, unplanned or no_activity. The tolerance is exclusive: exactly ±threshold is on track.
     */
    public static function status(int $planned, int $actual, int $threshold): string
    {
        if ($planned <= 0) {
            return $actual > 0 ? self::STATUS_UNPLANNED : self::STATUS_NO_ACTIVITY;
        }
        $difference = $actual - $planned;
        // Integer comparison of |difference| ÷ planned > threshold ÷ 100, without rounding
        if (abs($difference) * 100 > $threshold * $planned) {
            return $difference > 0 ? self::STATUS_OVER : self::STATUS_UNDER;
        }

        return self::STATUS_ON_TRACK;
    }

    /**
     * Whether the status needs attention: over, under or unplanned.
     */
    public static function isFlagged(string $status): bool
    {
        return in_array($status, [self::STATUS_OVER, self::STATUS_UNDER, self::STATUS_UNPLANNED], true);
    }
}
