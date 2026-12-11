<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Kind of a saved plan version: the approved baseline (number 0) or a change after approval.
 */
enum PlanVersionKind: string
{
    use LaravelEnumHelper;

    case Baseline = 'baseline';

    case Change = 'change';
}
