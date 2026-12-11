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
class PlanVersionUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Whether the client signed off: not_needed, pending or approved. Nothing else of a version can change.
            'client_signoff' => [
                'required',
                'string',
                Rule::enum(ClientSignoff::class),
            ],
        ];
    }

    public function getClientSignoff(): ClientSignoff
    {
        return ClientSignoff::from((string) $this->input('client_signoff'));
    }
}
