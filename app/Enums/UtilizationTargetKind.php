<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * What an organization default utilization target applies to. A member's own target wins,
 * then a default for their job title, then their department, then their employment type.
 */
enum UtilizationTargetKind: string
{
    use LaravelEnumHelper;

    case JobTitle = 'job_title';

    case Department = 'department';

    case EmploymentType = 'employment_type';
}
