<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class TimesheetApprovalEntriesRequest extends TimesheetDayIndexRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            // Member whose time entries are reviewed
            'member_id' => [
                'required',
                'string',
                'uuid',
            ],
        ]);
    }

    public function getMemberId(): string
    {
        return (string) $this->input('member_id');
    }
}
