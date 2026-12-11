<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Service\Resourcing\PlanImportService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanCopyRequest extends BaseFormRequest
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
            // Week (any day of it, Y-m-d) where the first planned week of the source lands. Default: the start of the project.
            'first_week' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // Copy role-only lines too (default true)
            'include_roles' => [
                'nullable',
                'boolean',
            ],
            // Scale every week by this percentage (1 to 1000), rounded to whole minutes. Default 100.
            'scale_percent' => [
                'nullable',
                'integer',
                'min:1',
                'max:1000',
            ],
            // add (default): add the hours to existing lines of the same person; replace: replace the weeks of those lines
            'mode' => [
                'nullable',
                'string',
                Rule::in([PlanImportService::MODE_ADD, PlanImportService::MODE_REPLACE]),
            ],
        ];
    }

    public function getFirstWeek(): ?Carbon
    {
        return $this->dateInput('first_week');
    }

    public function getIncludeRoles(): bool
    {
        return $this->input('include_roles') === null ? true : $this->boolean('include_roles');
    }

    public function getScalePercent(): ?int
    {
        $value = $this->input('scale_percent');

        return $value === null || $value === '' ? null : (int) $value;
    }

    public function getMode(): string
    {
        return $this->input('mode') === PlanImportService::MODE_REPLACE ? PlanImportService::MODE_REPLACE : PlanImportService::MODE_ADD;
    }
}
