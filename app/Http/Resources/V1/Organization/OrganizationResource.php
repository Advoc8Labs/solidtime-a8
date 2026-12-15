<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Organization;

use App\Enums\CurrencyFormat;
use App\Enums\DateFormat;
use App\Enums\IntervalFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Http\Resources\V1\BaseResource;
use App\Models\Organization;
use App\Service\BillingContract;
use App\Service\CurrencyService;
use Illuminate\Http\Request;

/**
 * @property Organization $resource
 */
class OrganizationResource extends BaseResource
{
    private bool $showBillableRate;

    /**
     * Create a new resource instance.
     *
     * @return void
     */
    public function __construct(Organization $resource, bool $showBillableRate)
    {
        parent::__construct($resource);

        $this->showBillableRate = $showBillableRate;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|int|null>
     */
    public function toArray(Request $request): array
    {
        $currencyService = app(CurrencyService::class);

        return [
            /** ID */
            'id' => $this->resource->id,
            /** Name */
            'name' => $this->resource->name,
            /** Personal organizations automatically created after registration */
            'is_personal' => $this->resource->personal_team,
            /** Billable rate in cents per hour */
            'billable_rate' => $this->showBillableRate ? $this->resource->billable_rate : null,
            /** Whether the organization's plan allows billable flags and rates */
            'can_use_billable_rates' => app(BillingContract::class)->canUseBillableRates($this->resource),
            /** Can members of the organization with role "employee" see the billable rates */
            'employees_can_see_billable_rates' => $this->resource->employees_can_see_billable_rates,
            /** Can members of the organization with role "employee" manage tasks in public projects and projects they are assigned to */
            'employees_can_manage_tasks' => $this->resource->employees_can_manage_tasks,
            /** Prevent creating overlapping time entries (only new entries) */
            'prevent_overlapping_time_entries' => $this->resource->prevent_overlapping_time_entries,
            /** Whether members of the organization can track breaks */
            'breaks_enabled' => $this->resource->breaks_enabled,
            /** Whether owners and admins get the weekly utilization email */
            'utilization_digest_enabled' => $this->resource->utilization_digest_enabled,
            /** A8: whether this server sends the Friday and Monday timesheet reminder emails at all (a server setting, read-only) */
            'timesheet_reminders_scheduled' => (bool) config('scheduling.tasks.timesheet_send_reminders'),
            /** A8: whether this server sends the weekly utilization email at all (a server setting, read-only) */
            'utilization_digest_scheduled' => (bool) config('scheduling.tasks.utilization_send_digest'),
            /** A8: plan vs actual, projects more than this many percent over or under the plan are flagged */
            'plan_variance_threshold' => $this->resource->plan_variance_threshold,
            /** A8: utilization colors, amber up to this many points under the target, red further under */
            'utilization_amber_points' => $this->resource->utilization_amber_points,
            /** IANA timezone of organization-level scheduled jobs, like the weekly utilization email */
            'timezone' => $this->resource->timezone,
            /** Currency code (ISO 4217) */
            'currency' => $this->resource->currency,
            /** @var string $currency_symbol Currency symbol */
            'currency_symbol' => $currencyService->getCurrencySymbol($this->resource->currency),
            /** @var NumberFormat $number_format Number format */
            'number_format' => $this->resource->number_format->value,
            /** @var CurrencyFormat $currency_format Currency format */
            'currency_format' => $this->resource->currency_format->value,
            /** @var DateFormat $date_format Date format */
            'date_format' => $this->resource->date_format->value,
            /** @var IntervalFormat $interval_format Interval format */
            'interval_format' => $this->resource->interval_format->value,
            /** @var TimeFormat $time_format Time format */
            'time_format' => $this->resource->time_format->value,
        ];
    }
}
