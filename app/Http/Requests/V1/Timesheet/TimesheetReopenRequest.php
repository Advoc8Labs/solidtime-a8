<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Approved dates of the current member's timesheet that the member asks to reopen
 *
 * @property Organization $organization Organization from model binding
 */
class TimesheetReopenRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule>>
     */
    public function rules(): array
    {
        return [
            // Approved days (Y-m-d) in the timezone of the user, at most 31
            'dates' => [
                'required',
                'array',
                'min:1',
                'max:31',
            ],
            'dates.*' => [
                'required',
                'date_format:Y-m-d',
                'distinct',
            ],
            // Why the days should be reopened, for the approver
            'message' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }

    /**
     * @return non-empty-list<string>
     */
    public function getDates(): array
    {
        $input = $this->input('dates');
        $dates = is_array($input) ? array_values(array_filter($input, 'is_string')) : [];
        if ($dates === []) {
            throw new \LogicException('The validation requires at least one date.');
        }

        return $dates;
    }

    public function getMessage(): ?string
    {
        $message = $this->input('message');
        if (! is_string($message)) {
            return null;
        }
        $message = trim($message);

        return $message === '' ? null : $message;
    }
}
