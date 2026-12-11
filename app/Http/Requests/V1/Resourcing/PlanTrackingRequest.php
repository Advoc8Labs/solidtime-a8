<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\PlanTrackingCompare;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanTrackingRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|In>>
     */
    public function rules(): array
    {
        return [
            // Plan to compare the actual time with: the latest version (default), the baseline (version 0) or the live plan.
            // Without that version the live plan is used.
            'compare' => [
                'nullable',
                'string',
                Rule::in(PlanTrackingCompare::values()),
            ],
        ];
    }

    public function getCompare(): PlanTrackingCompare
    {
        $value = $this->input('compare');

        return is_string($value) && $value !== '' ? PlanTrackingCompare::from($value) : PlanTrackingCompare::Latest;
    }
}
