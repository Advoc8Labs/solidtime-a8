<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Member;

use App\Enums\ContractCapPeriod;
use App\Enums\EmploymentType;
use App\Enums\Role;
use App\Enums\Weekday;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Member;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization
 */
class MemberUpdateRequest extends BaseFormRequest
{
    /**
     * Maximum weekly capacity: every hour of the week, in seconds
     */
    public const int MAX_WEEKLY_CAPACITY = 168 * 3600;

    /**
     * Maximum utilization target in percent of available capacity
     */
    public const int MAX_UTILIZATION_TARGET = 200;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            'role' => [
                'string',
                Rule::enum(Role::class),
            ],
            // Billable rate in cents per hour (example: 8000 means 80.00 in the organization's currency)
            'billable_rate' => array_merge(
                [
                    'nullable',
                ],
                $this->moneyRules()
            ),
            // Employment type (fte, freelance, crew), used by resourcing
            'employment_type' => [
                'string',
                Rule::enum(EmploymentType::class),
            ],
            // Job title, free text (example: "Video Editor")
            'job_title' => [
                'nullable',
                'string',
                'max:255',
            ],
            // Department, free text
            'department' => [
                'nullable',
                'string',
                'max:255',
            ],
            // Capacity in seconds per week, null means the organization default (40 hours)
            'weekly_capacity' => [
                'nullable',
                'integer',
                'min:0',
                'max:'.self::MAX_WEEKLY_CAPACITY,
            ],
            // Working days of the member, null means monday to friday
            'working_days' => [
                'nullable',
                'array',
                'min:1',
                'max:7',
            ],
            'working_days.*' => [
                'string',
                'distinct',
                Rule::enum(Weekday::class),
            ],
            // Cost rate in cents per hour, requires the resourcing:view-costs permission
            'cost_rate' => array_merge(
                [
                    'nullable',
                ],
                $this->moneyRules()
            ),
            // First day the member is available (format: Y-m-d), null means no limit
            'available_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last day the member is available (format: Y-m-d), null means no limit. Has to be on or after available_from.
            'available_until' => array_merge(
                [
                    'nullable',
                    'date_format:Y-m-d',
                ],
                $this->availableUntilOrderRules()
            ),
            // Billable utilization target in percent of available capacity, null means the organization defaults
            'utilization_target' => [
                'nullable',
                'integer',
                'min:0',
                'max:'.self::MAX_UTILIZATION_TARGET,
            ],
            // Contract cap in seconds per contract_cap_period, null removes the cap (and its period)
            'contract_cap_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:2147483647',
            ],
            // A8: member who approves this member's time, a member of the same organization (not the member itself), null removes it
            'approver_member_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Member::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Member> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
                ...$this->notSelfRules(),
            ],
            // Period of the contract cap (month, contract), required with a contract cap
            'contract_cap_period' => array_merge(
                [
                    'nullable',
                    'string',
                    Rule::enum(ContractCapPeriod::class),
                ],
                $this->contractCapPeriodRules()
            ),
        ];
    }

    /**
     * The contract cap period is required together with a contract cap. If contract_cap_seconds is not part of the
     * request, the stored cap of the member decides: a stored cap needs a period, without a cap no period can be set.
     *
     * @return array<string>
     */
    private function contractCapPeriodRules(): array
    {
        if ($this->has('contract_cap_seconds')) {
            return ['required_with:contract_cap_seconds'];
        }
        $member = $this->route('member');
        if (! $member instanceof Member) {
            // The rules are also evaluated without a bound route (e.g. during API docs generation)
            return [];
        }

        return $member->contract_cap_seconds !== null ? ['filled'] : ['prohibited'];
    }

    /**
     * A member is not its own approver.
     *
     * @return array<string>
     */
    private function notSelfRules(): array
    {
        $member = $this->route('member');

        return $member instanceof Member ? ['not_in:'.$member->getKey()] : [];
    }

    /**
     * available_until has to be on or after available_from. If available_from is not part of the request,
     * the stored value of the member is used.
     *
     * @return array<string>
     */
    private function availableUntilOrderRules(): array
    {
        if ($this->has('available_from')) {
            return ['after_or_equal:available_from'];
        }
        $member = $this->route('member');
        if ($member instanceof Member && $member->available_from !== null) {
            return ['after_or_equal:'.$member->available_from->toDateString()];
        }

        return [];
    }

    public function getBillableRate(): ?int
    {
        $input = $this->input('billable_rate');

        return $input !== null && $input !== 0 ? (int) $this->input('billable_rate') : null;
    }

    public function getRole(): Role
    {
        return Role::from($this->input('role'));
    }

    public function getEmploymentType(): EmploymentType
    {
        return EmploymentType::from($this->input('employment_type'));
    }

    public function getJobTitle(): ?string
    {
        return $this->nullableString('job_title');
    }

    public function getDepartment(): ?string
    {
        return $this->nullableString('department');
    }

    public function getWeeklyCapacity(): ?int
    {
        $input = $this->input('weekly_capacity');

        return $input !== null ? (int) $input : null;
    }

    /**
     * Working days as Weekday values, sorted from monday to sunday
     *
     * @return array<int, string>|null
     */
    public function getWorkingDays(): ?array
    {
        $input = $this->input('working_days');
        if ($input === null) {
            return null;
        }
        /** @var array<int, string> $input */
        $selected = array_map(fn (string $day): Weekday => Weekday::from($day), $input);

        return array_values(array_map(
            fn (Weekday $day): string => $day->value,
            array_filter(Weekday::cases(), fn (Weekday $day): bool => in_array($day, $selected, true))
        ));
    }

    public function getCostRate(): ?int
    {
        $input = $this->input('cost_rate');

        return $input !== null ? (int) $input : null;
    }

    public function getUtilizationTarget(): ?int
    {
        $input = $this->input('utilization_target');

        return $input !== null ? (int) $input : null;
    }

    public function getContractCapSeconds(): ?int
    {
        $input = $this->input('contract_cap_seconds');

        return $input !== null ? (int) $input : null;
    }

    public function getApproverMemberId(): ?string
    {
        $input = $this->input('approver_member_id');

        return $input !== null ? (string) $input : null;
    }

    public function getContractCapPeriod(): ?ContractCapPeriod
    {
        $input = $this->input('contract_cap_period');

        return $input !== null ? ContractCapPeriod::from((string) $input) : null;
    }

    public function getAvailableFrom(): ?Carbon
    {
        return $this->nullableDate('available_from');
    }

    public function getAvailableUntil(): ?Carbon
    {
        return $this->nullableDate('available_until');
    }

    private function nullableDate(string $key): ?Carbon
    {
        $input = $this->input($key);
        if ($input === null) {
            return null;
        }

        return Carbon::parse((string) $input)->startOfDay();
    }

    private function nullableString(string $key): ?string
    {
        $input = $this->input($key);
        if ($input === null) {
            return null;
        }
        $value = trim((string) $input);

        return $value === '' ? null : $value;
    }
}
