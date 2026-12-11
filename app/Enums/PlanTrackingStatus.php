<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Status of a project (or of one person on it) in the tracking of the plan, see BUILD_PLAN §6.
 */
enum PlanTrackingStatus: string
{
    use LaravelEnumHelper;

    case NotStarted = 'not_started';

    case OverBudget = 'over_budget';

    case Behind = 'behind';

    case Ahead = 'ahead';

    case OnTrack = 'on_track';
}
