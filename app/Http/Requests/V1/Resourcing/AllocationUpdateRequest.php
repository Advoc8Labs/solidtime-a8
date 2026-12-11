<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\ProjectAllocation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class AllocationUpdateRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|ExistsEloquent|RequiredIf>>
     */
    public function rules(): array
    {
        /** @var ProjectAllocation|null $allocation */
        $allocation = $this->route('allocation');

        return [
            // Assigns the line to a person (e.g. a role line to the person who does it). A person who is not a member of the project yet becomes one. A line can not be unassigned.
            'member_id' => [
                'sometimes',
                'required',
                'string',
                $this->memberInOrganizationRule(),
            ],
            // Role of the line. Can only be removed from a line that is assigned to a person.
            'role_label' => [
                'sometimes',
                Rule::requiredIf(fn (): bool => $allocation instanceof ProjectAllocation && $allocation->member_id === null && ! $this->filled('member_id')),
                'nullable',
                'string',
                'max:255',
            ],
            // Whether the line is a tentative booking
            'is_tentative' => [
                'sometimes',
                'boolean',
            ],
            // Free text note
            'note' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],
            // New total in seconds, spread evenly over the weeks that have planned time (or the project window if there are none). 0 removes all planned time.
            'total_seconds' => [
                'sometimes',
                'integer',
                'min:0',
                'max:2147483647',
            ],
        ];
    }

    public function getMemberId(): string
    {
        return (string) $this->input('member_id');
    }

    public function getRoleLabel(): ?string
    {
        $value = $this->input('role_label');

        return $value === null || $value === '' ? null : (string) $value;
    }

    public function getIsTentative(): bool
    {
        return (bool) $this->input('is_tentative');
    }

    public function getNote(): ?string
    {
        $value = $this->input('note');

        return $value === null || $value === '' ? null : (string) $value;
    }

    public function getTotalSeconds(): int
    {
        return (int) $this->input('total_seconds');
    }
}
