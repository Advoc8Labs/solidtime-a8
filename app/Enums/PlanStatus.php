<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Stage of a project's resourcing plan.
 */
enum PlanStatus: string
{
    use LaravelEnumHelper;

    case None = 'none';

    case Estimate = 'estimate';

    case Approved = 'approved';
}
