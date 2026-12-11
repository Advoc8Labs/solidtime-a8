<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\EmploymentType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Service\Resourcing\WeekService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class TeamIndexRequest extends BaseFormRequest
{
    use ResourcingRules;

    public const int MAX_WEEKS = 52;

    public const int DEFAULT_WEEKS = 10;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // First week (any day of it, Y-m-d). Defaults to the current week.
            'from' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last week (any day of it, Y-m-d). Defaults to 9 weeks after the first week. At most 52 weeks.
            'to' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $from = $this->getFrom();
                    $to = $this->getTo();
                    if ($from === null || $to === null) {
                        return;
                    }
                    if ($to->lt($from)) {
                        $fail('The '.$attribute.' must be a date after or equal to from.');

                        return;
                    }
                    if (count(app(WeekService::class)->weekKeysBetween($from, $to)) > self::MAX_WEEKS) {
                        $fail('At most '.self::MAX_WEEKS.' weeks can be shown at once.');
                    }
                },
            ],
            // Filter: only people who share a project plan with the current member (and the current member)
            'mine' => [
                'string',
                'in:true,false',
            ],
            // Search: case-insensitive part of the job title, or of the role label of a plan line of the person
            'role' => [
                'nullable',
                'string',
                'max:255',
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
            // Search: free seconds (capacity minus firm load) that a person needs in every week
            'min_free_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:604800',
            ],
            // Filter: include placeholder members (default false)
            'include_placeholders' => [
                'string',
                'in:true,false',
            ],
        ];
    }

    public function getFrom(): ?Carbon
    {
        return $this->dateInput('from');
    }

    public function getTo(): ?Carbon
    {
        return $this->dateInput('to');
    }

    public function getMine(): bool
    {
        return $this->input('mine') === 'true';
    }

    public function getRole(): ?string
    {
        $role = $this->input('role');
        if (! is_string($role)) {
            return null;
        }
        $role = trim($role);

        return $role === '' ? null : $role;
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

    public function getMinFreeSeconds(): ?int
    {
        $value = $this->input('min_free_seconds');
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    public function getIncludePlaceholders(): bool
    {
        return $this->input('include_placeholders') === 'true';
    }
}
