<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\ClientSignoff;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanVersionStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Why the plan changed
            'reason' => [
                'required',
                'string',
                'max:2000',
            ],
            // Whether the client signed off on the change: not_needed (default), pending or approved
            'client_signoff' => [
                'sometimes',
                'string',
                Rule::enum(ClientSignoff::class),
            ],
        ];
    }

    public function getReason(): string
    {
        return trim((string) $this->input('reason'));
    }

    public function getClientSignoff(): ClientSignoff
    {
        return $this->has('client_signoff')
            ? ClientSignoff::from((string) $this->input('client_signoff'))
            : ClientSignoff::NotNeeded;
    }
}
