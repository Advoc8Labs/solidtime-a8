<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Enums\TimesheetDayStatus;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class TimesheetApprovalIndexRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Status of the days, default: submitted (waiting for review)
            'status' => [
                'nullable',
                'string',
                Rule::enum(TimesheetDayStatus::class),
            ],
            // Only days on or after this day (Y-m-d)
            'start' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // Only days on or before this day (Y-m-d)
            'end' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // Only days of this member
            'member_id' => [
                'nullable',
                'string',
                'uuid',
            ],
            // A8: true: only days whose member asked to reopen them (with status approved), whatever start and end
            'reopen_requested' => [
                'nullable',
                'string',
                'in:true,false',
            ],
        ];
    }

    public function getStatus(): TimesheetDayStatus
    {
        $status = $this->input('status');

        return is_string($status) ? TimesheetDayStatus::from($status) : TimesheetDayStatus::Submitted;
    }

    public function getStart(): ?string
    {
        $value = $this->input('start');

        return is_string($value) ? $value : null;
    }

    public function getEnd(): ?string
    {
        $value = $this->input('end');

        return is_string($value) ? $value : null;
    }

    public function getReopenRequested(): bool
    {
        return $this->input('reopen_requested') === 'true';
    }

    public function getMemberId(): ?string
    {
        $value = $this->input('member_id');

        return is_string($value) ? $value : null;
    }
}
