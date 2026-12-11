<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class AllocationStoreRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|ExistsEloquent|\Closure>>
     */
    public function rules(): array
    {
        return [
            // Person of the line. A person who is not a member of the project yet becomes one. Required without role_label.
            'member_id' => [
                'nullable',
                'string',
                'required_without:role_label',
                $this->memberInOrganizationRule(),
            ],
            // Role of the line (e.g. "Designer"). Required without member_id, a line with a role only is not assigned to a person yet.
            'role_label' => [
                'nullable',
                'string',
                'max:255',
                'required_without:member_id',
            ],
            // Whether the line is a tentative booking. Every line of a project whose plan is an estimate counts as tentative anyway.
            'is_tentative' => [
                'sometimes',
                'boolean',
            ],
            // Free text note
            'note' => [
                'nullable',
                'string',
                'max:5000',
            ],
            // Total planned seconds, spread evenly over the weeks from starts_on to ends_on (default: the project window)
            'total_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:2147483647',
            ],
            // First day to spread the total over (Y-m-d)
            'starts_on' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last day to spread the total over (Y-m-d)
            'ends_on' => [
                'bail',
                'nullable',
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

    public function getIsTentative(): bool
    {
        return (bool) $this->input('is_tentative', false);
    }

    public function getNote(): ?string
    {
        $value = $this->input('note');

        return $value === null || $value === '' ? null : (string) $value;
    }

    public function getTotalSeconds(): ?int
    {
        $value = $this->input('total_seconds');

        return $value === null ? null : (int) $value;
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
