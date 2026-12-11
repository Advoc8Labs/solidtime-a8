<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Enums\UtilizationTargetKind;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * Fields that are not part of the request keep their stored value. The value is checked against the kind after the update.
 *
 * @property Organization $organization Organization from model binding
 */
class UtilizationTargetDefaultUpdateRequest extends BaseFormRequest
{
    use UtilizationTargetDefaultRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule>>
     */
    public function rules(): array
    {
        return [
            // What the default applies to (job_title, department, employment_type)
            'kind' => [
                'sometimes',
                'required',
                'string',
                new Enum(UtilizationTargetKind::class),
            ],
            // Job title, department or employment type (fte, freelance, crew), matched case-insensitively. Unique per kind in the organization, ignoring case.
            'value' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],
            // Billable utilization target in percent of available capacity
            'target' => [
                'sometimes',
                'required',
                'integer',
                'min:0',
                'max:'.self::MAX_TARGET,
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateKindAndValue($validator),
        ];
    }

    public function getKind(): UtilizationTargetKind
    {
        return UtilizationTargetKind::from((string) $this->input('kind'));
    }

    /**
     * Value as sent, normalize it with normalizeValue for the kind after the update
     */
    public function getValue(): string
    {
        return (string) $this->input('value');
    }

    public function getTarget(): int
    {
        return (int) $this->input('target');
    }

    protected function effectiveKind(): ?UtilizationTargetKind
    {
        if ($this->has('kind')) {
            return UtilizationTargetKind::tryFrom((string) $this->input('kind'));
        }

        return $this->ignoredDefault()?->kind;
    }

    protected function effectiveValue(): ?string
    {
        if ($this->has('value')) {
            $value = $this->input('value');

            return is_string($value) ? $value : null;
        }

        return $this->ignoredDefault()?->value;
    }

    protected function ignoredDefault(): ?UtilizationTargetDefault
    {
        $default = $this->route('utilizationTargetDefault');

        return $default instanceof UtilizationTargetDefault ? $default : null;
    }
}
