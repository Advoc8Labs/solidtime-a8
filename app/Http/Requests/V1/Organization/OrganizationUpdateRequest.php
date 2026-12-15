<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Organization;

use App\Enums\CurrencyFormat;
use App\Enums\DateFormat;
use App\Enums\IntervalFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Concerns\UpdatesExistingTimeEntries;
use App\Models\Organization;
use App\Rules\CurrencyRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class OrganizationUpdateRequest extends BaseFormRequest
{
    use UpdatesExistingTimeEntries;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|\Illuminate\Contracts\Validation\Rule|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'string',
                'max:255',
            ],
            'currency' => [
                'string',
                new CurrencyRule,
            ],
            // Billable rate in cents per hour (example: 8000 means 80.00 in the organization's currency)
            'billable_rate' => array_merge(
                [
                    'nullable',
                ],
                $this->moneyRules()
            ),
            // A8: also set the new billable rate on the existing billable time entries that use it, including entries of approved
            // timesheets. Default false: existing time entries keep their billable rate and only new time entries use the new rate.
            'update_existing_time_entries' => [
                'boolean',
            ],
            'employees_can_see_billable_rates' => [
                'boolean',
            ],
            'employees_can_manage_tasks' => [
                'boolean',
            ],
            'prevent_overlapping_time_entries' => [
                'boolean',
            ],
            'breaks_enabled' => [
                'boolean',
            ],
            // Send the weekly utilization email to owners and admins
            'utilization_digest_enabled' => [
                'boolean',
            ],
            // A8: plan vs actual, flag projects more than this many percent over or under the plan (1 to 100)
            'plan_variance_threshold' => [
                'integer',
                'min:1',
                'max:100',
            ],
            // A8: utilization colors, amber up to this many points under the target, red further under (0 to 100)
            'utilization_amber_points' => [
                'integer',
                'min:0',
                'max:100',
            ],
            // A8: IANA timezone of organization-level scheduled jobs, like the weekly utilization email
            'timezone' => [
                'string',
                'timezone:all',
            ],
            'number_format' => [
                Rule::enum(NumberFormat::class),
            ],
            'currency_format' => [
                Rule::enum(CurrencyFormat::class),
            ],
            'date_format' => [
                Rule::enum(DateFormat::class),
            ],
            'interval_format' => [
                Rule::enum(IntervalFormat::class),
            ],
            'time_format' => [
                Rule::enum(TimeFormat::class),
            ],
        ];
    }

    public function getName(): ?string
    {
        return $this->has('name') ? (string) $this->input('name') : null;
    }

    public function getCurrency(): ?string
    {
        return $this->has('currency') ? (string) $this->input('currency') : null;
    }

    public function getNumberFormat(): ?NumberFormat
    {
        return $this->has('number_format') ? NumberFormat::from($this->input('number_format')) : null;
    }

    public function getCurrencyFormat(): ?CurrencyFormat
    {
        return $this->has('currency_format') ? CurrencyFormat::from($this->input('currency_format')) : null;
    }

    public function getDateFormat(): ?DateFormat
    {
        return $this->has('date_format') ? DateFormat::from($this->input('date_format')) : null;
    }

    public function getIntervalFormat(): ?IntervalFormat
    {
        return $this->has('interval_format') ? IntervalFormat::from($this->input('interval_format')) : null;
    }

    public function getTimeFormat(): ?TimeFormat
    {
        return $this->has('time_format') ? TimeFormat::from($this->input('time_format')) : null;
    }

    public function getBillableRate(): ?int
    {
        $input = $this->input('billable_rate');

        return $input !== null && $input !== 0 ? (int) $this->input('billable_rate') : null;
    }

    public function getEmployeesCanSeeBillableRates(): ?bool
    {
        return $this->has('employees_can_see_billable_rates') ? $this->boolean('employees_can_see_billable_rates') : null;
    }

    public function getEmployeesCanManageTasks(): ?bool
    {
        return $this->has('employees_can_manage_tasks') ? $this->boolean('employees_can_manage_tasks') : null;
    }

    public function getPreventOverlappingTimeEntries(): ?bool
    {
        return $this->has('prevent_overlapping_time_entries') ? $this->boolean('prevent_overlapping_time_entries') : null;
    }

    public function getBreaksEnabled(): ?bool
    {
        return $this->has('breaks_enabled') ? $this->boolean('breaks_enabled') : null;
    }

    public function getUtilizationDigestEnabled(): ?bool
    {
        return $this->has('utilization_digest_enabled') ? $this->boolean('utilization_digest_enabled') : null;
    }

    public function getPlanVarianceThreshold(): ?int
    {
        return $this->has('plan_variance_threshold') ? $this->integer('plan_variance_threshold') : null;
    }

    public function getUtilizationAmberPoints(): ?int
    {
        return $this->has('utilization_amber_points') ? $this->integer('utilization_amber_points') : null;
    }

    public function getTimezone(): ?string
    {
        return $this->has('timezone') ? (string) $this->input('timezone') : null;
    }
}
