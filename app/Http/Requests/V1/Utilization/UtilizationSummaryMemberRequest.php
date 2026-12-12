<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A8: hours by project of one person for one month or quarter.
 *
 * @property Organization $organization Organization from model binding
 */
class UtilizationSummaryMemberRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            // Period: a month (Y-m, example: 2026-11) or a quarter (Y-Qn, example: 2026-Q4). Defaults to the current month.
            'period' => [
                'nullable',
                'string',
                'regex:'.UtilizationSummaryRequest::PERIOD_PATTERN,
            ],
        ];
    }

    public function getPeriod(): ?string
    {
        $period = $this->input('period');

        return is_string($period) && preg_match(UtilizationSummaryRequest::PERIOD_PATTERN, $period) === 1 ? $period : null;
    }
}
