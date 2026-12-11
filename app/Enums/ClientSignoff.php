<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Whether the client signed off on a plan change.
 */
enum ClientSignoff: string
{
    use LaravelEnumHelper;

    case NotNeeded = 'not_needed';

    case Pending = 'pending';

    case Approved = 'approved';
}
