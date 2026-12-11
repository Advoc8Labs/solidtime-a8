<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Enums\EmploymentType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Resourcing\ResourcingRules;
use App\Models\Organization;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class UtilizationIndexRequest extends BaseFormRequest
{
    use ResourcingRules;
    use UtilizationMonthRules;

    /** The last month can be at most this many months after the first month */
    public const int MAX_MONTHS_AFTER_FROM = 24;

    /** Default first month: this many months before the current month */
    public const int DEFAULT_MONTHS_BEFORE = 3;

    /** Default last month: this many months after the current month */
    public const int DEFAULT_MONTHS_AFTER = 2;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule|Closure>>
     */
    public function rules(): array
    {
        return [
            // First month (Y-m). Defaults to 3 months before the current month.
            'from' => [
                'bail',
                'nullable',
                'date_format:Y-m',
            ],
            // Last month (Y-m). Defaults to 2 months after the current month. At most 24 months after the first month.
            'to' => [
                'bail',
                'nullable',
                'date_format:Y-m',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $from = $this->getFrom();
                    $to = $this->getTo();
                    if ($from === null || $to === null) {
                        return;
                    }
                    if ($to < $from) {
                        $fail('The '.$attribute.' must be a month after or equal to from.');

                        return;
                    }
                    if ($this->monthsBetween($from, $to) > self::MAX_MONTHS_AFTER_FROM) {
                        $fail('The '.$attribute.' can be at most '.self::MAX_MONTHS_AFTER_FROM.' months after from.');
                    }
                },
            ],
            // Filter: department (case-insensitive, exact)
            'department' => [
                'nullable',
                'string',
                'max:255',
            ],
            // Filter: employment type
            'type' => [
                'nullable',
                'string',
                Rule::enum(EmploymentType::class),
            ],
            // Filter: only this member. Members with only utilization:view:own can only ask for themselves.
            'member_id' => [
                'nullable',
                'string',
                $this->memberInOrganizationRule(),
            ],
            // Filter: include placeholder members (default true)
            'include_placeholders' => [
                'string',
                'in:true,false',
            ],
        ];
    }

    /**
     * First month (Y-m) if given and valid.
     */
    public function getFrom(): ?string
    {
        return $this->monthInput('from');
    }

    /**
     * Last month (Y-m) if given and valid.
     */
    public function getTo(): ?string
    {
        return $this->monthInput('to');
    }

    public function getDepartment(): ?string
    {
        $department = $this->input('department');
        if (! is_string($department)) {
            return null;
        }
        $department = trim($department);

        return $department === '' ? null : $department;
    }

    public function getType(): ?EmploymentType
    {
        $type = $this->input('type');
        if (! is_string($type) || $type === '') {
            return null;
        }

        return EmploymentType::from($type);
    }

    public function getMemberId(): ?string
    {
        $memberId = $this->input('member_id');

        return is_string($memberId) && $memberId !== '' ? $memberId : null;
    }

    public function getIncludePlaceholders(): bool
    {
        return $this->input('include_placeholders') !== 'false';
    }
}
