<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Kind of problem in the "Needs attention" list of the plan tracking, see BUILD_PLAN §6.
 */
enum PlanAttentionType: string
{
    use LaravelEnumHelper;

    /** The firm load of the member in a week is over their capacity */
    case OverCapacity = 'over_capacity';

    /** The member logged time on the project but has no plan line */
    case UnplannedTime = 'unplanned_time';

    /** The member logged under 50% of the plan for 2 or more finished weeks in a row */
    case UnderBurn = 'under_burn';

    /** Hours are planned after the end of the project */
    case PastEnd = 'past_end';

    /** A role line without a person has hours within the next 2 weeks */
    case UnassignedRole = 'unassigned_role';

    /** Hours are planned in a week where the member has no capacity (leave, holidays, availability) */
    case LeaveConflict = 'leave_conflict';
}
