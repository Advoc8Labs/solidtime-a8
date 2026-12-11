<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class AllocationSplitRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|ExistsEloquent>>
     */
    public function rules(): array
    {
        return [
            // Share of the planned time of every week that moves to the other line (1 to 99)
            'percent' => [
                'required',
                'integer',
                'min:1',
                'max:99',
            ],
            // Person who gets the time. If they already have a line on the project, the time is added to it. Required without role_label.
            'member_id' => [
                'nullable',
                'string',
                'required_without:role_label',
                $this->memberInOrganizationRule(),
            ],
            // Role of a new role-only line that gets the time. Required without member_id.
            'role_label' => [
                'nullable',
                'string',
                'max:255',
                'required_without:member_id',
            ],
        ];
    }

    public function getPercent(): int
    {
        return (int) $this->input('percent');
    }

    public function getMemberId(): ?string
    {
        $value = $this->input('member_id');

        return $value === null || $value === '' ? null : (string) $value;
    }

    public function getRoleLabel(): ?string
    {
        $value = $this->input('role_label');

        return $value === null || $value === '' ? null : (string) $value;
    }
}
