<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Utilization;

use App\Enums\EmploymentType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Resourcing\ResourcingRules;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A8: department utilization for one month or quarter.
 *
 * @property Organization $organization Organization from model binding
 */
class UtilizationSummaryRequest extends BaseFormRequest
{
    use ResourcingRules;

    /** A month (2026-11) or a quarter (2026-Q4) */
    public const string PERIOD_PATTERN = '/^\d{4}-(0[1-9]|1[0-2]|Q[1-4])$/';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Period: a month (Y-m, example: 2026-11) or a quarter (Y-Qn, example: 2026-Q4). Defaults to the current month.
            'period' => [
                'nullable',
                'string',
                'regex:'.self::PERIOD_PATTERN,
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
            // Filter: include placeholder members (default false)
            'include_placeholders' => [
                'string',
                'in:true,false',
            ],
        ];
    }

    public function getPeriod(): ?string
    {
        $period = $this->input('period');

        return is_string($period) && preg_match(self::PERIOD_PATTERN, $period) === 1 ? $period : null;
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

        return is_string($type) && $type !== '' ? EmploymentType::from($type) : null;
    }

    public function getMemberId(): ?string
    {
        $memberId = $this->input('member_id');

        return is_string($memberId) && $memberId !== '' ? $memberId : null;
    }

    public function getIncludePlaceholders(): bool
    {
        return $this->input('include_placeholders') === 'true';
    }
}
