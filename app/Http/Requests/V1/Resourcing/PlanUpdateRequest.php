<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanUpdateRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|In>>
     */
    public function rules(): array
    {
        return [
            // First day of the plan window (Y-m-d), null removes it
            'starts_on' => [
                'bail',
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last day of the plan window (Y-m-d), null removes it
            'ends_on' => [
                'bail',
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Stage of the plan: none or estimate. An approved plan is changed with plan versions.
            'plan_status' => [
                'sometimes',
                'string',
                Rule::in([PlanStatus::None->value, PlanStatus::Estimate->value]),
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

    public function getPlanStatus(): PlanStatus
    {
        return PlanStatus::from((string) $this->input('plan_status'));
    }
}
