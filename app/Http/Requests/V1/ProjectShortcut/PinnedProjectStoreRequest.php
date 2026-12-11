<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ProjectShortcut;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class PinnedProjectStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // ID of the project to pin
            'project_id' => [
                'required',
                'string',
                'uuid',
            ],
        ];
    }

    public function getProjectId(): string
    {
        return (string) $this->input('project_id');
    }
}
