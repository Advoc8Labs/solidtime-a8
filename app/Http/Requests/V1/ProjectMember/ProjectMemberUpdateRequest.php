<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ProjectMember;

use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Concerns\UpdatesExistingTimeEntries;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class ProjectMemberUpdateRequest extends BaseFormRequest
{
    use UpdatesExistingTimeEntries;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            // Billable rate in cents per hour (example: 8000 means 80.00 in the organization's currency)
            'billable_rate' => array_merge(
                [
                    'nullable',
                ],
                $this->moneyRules()
            ),
            // A8: also set the new billable rate on the existing billable time entries that use it, including entries of approved
            // timesheets. Default false: existing time entries keep their billable rate and only new time entries use the new rate.
            'update_existing_time_entries' => [
                'boolean',
            ],
        ];
    }

    public function getBillableRate(): ?int
    {
        $input = $this->input('billable_rate');

        return $input !== null && $input !== 0 ? (int) $this->input('billable_rate') : null;
    }
}
