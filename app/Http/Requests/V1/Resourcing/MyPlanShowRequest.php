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
class MyPlanShowRequest extends BaseFormRequest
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
            // Any day of the week (Y-m-d). Defaults to today in the timezone of the user.
            'week' => [
                'nullable',
                'date_format:Y-m-d',
            ],
        ];
    }

    public function getWeek(): ?Carbon
    {
        return $this->dateInput('week');
    }
}
