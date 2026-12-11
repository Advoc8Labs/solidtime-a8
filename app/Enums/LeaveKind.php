<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Kind of a member leave, every kind reduces the capacity to zero on the days it covers.
 */
enum LeaveKind: string
{
    use LaravelEnumHelper;

    case Holiday = 'holiday';

    case Sick = 'sick';

    case Other = 'other';
}
