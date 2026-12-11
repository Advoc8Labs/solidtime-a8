<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Plan that the tracking of a project compares the actual hours with.
 */
enum PlanTrackingCompare: string
{
    use LaravelEnumHelper;

    /** The latest saved plan version (the baseline or the latest change), the live plan if there is none */
    case Latest = 'latest';

    /** The approved baseline (version 0), the live plan if there is none */
    case Baseline = 'baseline';

    /** The current plan lines, including unsaved changes */
    case Live = 'live';
}
