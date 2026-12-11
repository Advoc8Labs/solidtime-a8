<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class AllocationShiftRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            // Number of weeks to move by, negative moves earlier
            'weeks' => [
                'required',
                'integer',
                'min:-520',
                'max:520',
                'not_in:0',
            ],
        ];
    }

    public function getWeeks(): int
    {
        return (int) $this->input('weeks');
    }
}
