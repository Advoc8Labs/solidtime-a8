<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * How a member is employed, used for capacity (holidays only apply to FTE) and resourcing filters.
 */
enum EmploymentType: string
{
    use LaravelEnumHelper;

    case Fte = 'fte';

    case Freelance = 'freelance';

    case Crew = 'crew';
}
