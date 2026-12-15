<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Concerns;

/**
 * A8: a billable rate change applies to new time entries only, unless the request asks to also re-price the
 * existing billable time entries that use the rate ("update_existing_time_entries": true). The request declares
 * the rule itself (inline, so the API docs pick up its description).
 */
trait UpdatesExistingTimeEntries
{
    public function getUpdateExistingTimeEntries(): bool
    {
        return $this->boolean('update_existing_time_entries');
    }
}
