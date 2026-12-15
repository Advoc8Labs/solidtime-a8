<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ProjectMember;

use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Concerns\UpdatesExistingTimeEntries;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A8: removing a project member with a project rate can re-price their existing time entries on the project.
 *
 * @property Organization $organization Organization from model binding
 */
class ProjectMemberDestroyRequest extends BaseFormRequest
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
            // A8: if the project member had a project rate, also re-price their existing billable time entries on the project
            // with the rate that applies now (project, member or organization rate). Default false: existing time entries
            // keep their billable rate.
            'update_existing_time_entries' => [
                'boolean',
            ],
        ];
    }
}
