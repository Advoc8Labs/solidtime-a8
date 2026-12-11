<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * @property Organization $organization Organization from model binding
 */
class AllocationStretchRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // First day to spread over (Y-m-d), defaults to the first planned week of the line, or the project start
            'starts_on' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last day to spread over (Y-m-d). The total of the line is spread evenly over all weeks up to this day.
            'ends_on' => [
                'bail',
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $start = $this->getStartsOn();
                    $end = $this->getEndsOn();
                    if ($start !== null && $end !== null && $end->lt($start)) {
                        $fail('The '.$attribute.' must be a date after or equal to starts_on.');
                    }
                },
            ],
        ];
    }

    public function getStartsOn(): ?Carbon
    {
        return $this->dateInput('starts_on');
    }

    public function getEndsOn(): ?Carbon
    {
        return $this->dateInput('ends_on');
    }
}
