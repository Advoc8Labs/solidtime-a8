<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Enums\EmploymentType;
use App\Enums\UtilizationTargetKind;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use Illuminate\Validation\Validator;

/**
 * Shared checks of the utilization target default requests. The value depends on the kind: for employment_type
 * it has to be an employment type, and it has to be unique per kind in the organization, ignoring case.
 *
 * @property Organization $organization Organization from model binding
 */
trait UtilizationTargetDefaultRules
{
    /**
     * Maximum target in percent of available capacity
     */
    public const int MAX_TARGET = 200;

    /**
     * Kind after the request: the requested kind, or the stored kind for updates without a kind.
     */
    abstract protected function effectiveKind(): ?UtilizationTargetKind;

    /**
     * Value after the request (not normalized yet): the requested value, or the stored value for updates without a value.
     */
    abstract protected function effectiveValue(): ?string;

    /**
     * The default that is updated, it is ignored in the uniqueness check
     */
    abstract protected function ignoredDefault(): ?UtilizationTargetDefault;

    /**
     * Normalizes a value: trims whitespace, employment types are stored in lower case like the enum values.
     */
    public function normalizeValue(UtilizationTargetKind $kind, string $value): string
    {
        $value = trim($value);
        if ($kind === UtilizationTargetKind::EmploymentType) {
            return mb_strtolower($value);
        }

        return $value;
    }

    /**
     * Checks the combination of kind and value, the errors are reported on the value.
     */
    protected function validateKindAndValue(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['kind', 'value'])) {
            return;
        }
        $kind = $this->effectiveKind();
        $value = $this->effectiveValue();
        if ($kind === null || $value === null) {
            return;
        }
        $value = $this->normalizeValue($kind, $value);

        if ($kind === UtilizationTargetKind::EmploymentType && EmploymentType::tryFrom($value) === null) {
            $validator->errors()->add('value', __('validation.utilization_target_default_invalid_employment_type'));

            return;
        }

        $query = UtilizationTargetDefault::query()
            ->whereBelongsTo($this->organization, 'organization')
            ->where('kind', '=', $kind->value)
            ->whereRaw('LOWER(value) = LOWER(?)', [$value]);
        $ignored = $this->ignoredDefault();
        if ($ignored !== null) {
            $query->whereKeyNot($ignored->getKey());
        }
        if ($query->exists()) {
            $validator->errors()->add('value', __('validation.utilization_target_default_already_exists'));
        }
    }
}
