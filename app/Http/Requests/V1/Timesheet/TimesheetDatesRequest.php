<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * Dates of the current member's timesheet to submit or withdraw
 *
 * @property Organization $organization Organization from model binding
 */
class TimesheetDatesRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // Days (Y-m-d) in the timezone of the user, at most 31. Days more than a week ahead can not be submitted.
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
                'before_or_equal:'.Carbon::now()->addWeek()->toDateString(),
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
}
