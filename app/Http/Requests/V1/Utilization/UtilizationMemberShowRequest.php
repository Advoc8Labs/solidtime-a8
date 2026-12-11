<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class UtilizationMemberShowRequest extends BaseFormRequest
{
    use UtilizationMonthRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // Month (Y-m). Defaults to the current month.
            'month' => [
                'nullable',
                'date_format:Y-m',
            ],
        ];
    }

    /**
     * Month (Y-m) if given and valid.
     */
    public function getMonth(): ?string
    {
        return $this->monthInput('month');
    }
}
