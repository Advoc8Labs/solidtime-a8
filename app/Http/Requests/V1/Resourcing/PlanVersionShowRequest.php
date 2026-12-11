<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanVersionShowRequest extends BaseFormRequest
{
    public const string COMPARE_PREVIOUS = 'previous';

    public const string COMPARE_LIVE = 'live';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|In>>
     */
    public function rules(): array
    {
        return [
            // What the diff compares the version to: previous (default; the previous version, or an empty plan for the baseline) or live (the current plan)
            'compare' => [
                'sometimes',
                'string',
                Rule::in([self::COMPARE_PREVIOUS, self::COMPARE_LIVE]),
            ],
        ];
    }

    public function getCompare(): string
    {
        return $this->input('compare') === self::COMPARE_LIVE ? self::COMPARE_LIVE : self::COMPARE_PREVIOUS;
    }
}
