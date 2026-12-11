<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Period a member's contract cap applies to: per calendar month, or the whole contract
 * (the availability window of the member, available_from to available_until).
 */
enum ContractCapPeriod: string
{
    use LaravelEnumHelper;

    case Month = 'month';

    case Contract = 'contract';
}
