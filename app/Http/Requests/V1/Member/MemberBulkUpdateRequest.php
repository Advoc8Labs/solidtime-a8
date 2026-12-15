<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Member;

use App\Enums\EmploymentType;
use App\Http\Requests\V1\BaseFormRequest;
use App\Http\Requests\V1\Concerns\UpdatesExistingTimeEntries;
use App\Models\Member;
use App\Models\Organization;
use App\Service\MemberSettingsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * A8: settings of many members at once. Every item names a member and the fields to set; a missing field is left
 * as it is, null clears it (except employment_type).
 *
 * @property Organization $organization Organization from model binding
 *
 * @phpstan-import-type MemberSettings from MemberSettingsService
 */
class MemberBulkUpdateRequest extends BaseFormRequest
{
    use UpdatesExistingTimeEntries;

    /** Most members in one request */
    public const int MAX_MEMBERS = 500;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        return [
            // Members to update, at most 500
            'members' => [
                'required',
                'array',
                'min:1',
                'max:'.self::MAX_MEMBERS,
            ],
            // A8: also set the new billable rate on the existing billable time entries that use it, including entries of approved
            // timesheets. Default false: existing time entries keep their billable rate and only new time entries use the new rate.
            'update_existing_time_entries' => [
                'boolean',
            ],
            // ID of the member (membership), once per request
            'members.*.id' => [
                'required',
                'string',
                'distinct',
                $this->memberRule(),
            ],
            // Employment type (fte, freelance, crew)
            'members.*.employment_type' => [
                'string',
                Rule::enum(EmploymentType::class),
            ],
            // Department, free text
            'members.*.department' => [
                'nullable',
                'string',
                'max:255',
            ],
            // Capacity in seconds per week, null means the default (40 hours)
            'members.*.weekly_capacity' => [
                'nullable',
                'integer',
                'min:0',
                'max:'.MemberUpdateRequest::MAX_WEEKLY_CAPACITY,
            ],
            // Billable utilization target in percent of available capacity, null means the organization defaults
            'members.*.utilization_target' => [
                'nullable',
                'integer',
                'min:0',
                'max:'.MemberUpdateRequest::MAX_UTILIZATION_TARGET,
            ],
            // Billable rate in cents per hour, null (or 0) removes it. Ignored if the organization cannot use billable rates.
            'members.*.billable_rate' => array_merge(['nullable'], $this->moneyRules()),
            // Cost rate in cents per hour, requires the resourcing:view-costs permission
            'members.*.cost_rate' => array_merge(['nullable'], $this->moneyRules()),
            // Member who approves this member's timesheet, another member of the same organization, not a placeholder
            'members.*.timesheet_approver_member_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Member::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Member> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization')
                        ->whereHas('user', fn (Builder $user): Builder => $user->where('is_placeholder', '=', false));
                })->uuid(),
            ],
        ];
    }

    /**
     * A member is not its own approver.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $items = $this->input('members');
                if (! is_array($items)) {
                    return;
                }
                foreach ($items as $index => $item) {
                    if (is_array($item) && isset($item['id'], $item['timesheet_approver_member_id']) && $item['id'] === $item['timesheet_approver_member_id']) {
                        $validator->errors()->add('members.'.$index.'.timesheet_approver_member_id', 'A member cannot be their own approver.');
                    }
                }
            },
        ];
    }

    /**
     * Whether a cost rate is part of any item.
     */
    public function hasCostRate(): bool
    {
        foreach ($this->items() as $item) {
            if (array_key_exists('cost_rate', $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Changes keyed by member ID, only the fields that are part of each item.
     *
     * @return array<string, MemberSettings>
     */
    public function getChanges(bool $withBillableRate): array
    {
        $changes = [];
        foreach ($this->items() as $item) {
            $fields = [];
            foreach (MemberSettingsService::FIELDS as $field) {
                if (! array_key_exists($field, $item)) {
                    continue;
                }
                if ($field === 'billable_rate' && ! $withBillableRate) {
                    continue;
                }
                $value = $item[$field];
                $fields[$field] = match ($field) {
                    'employment_type' => EmploymentType::from((string) $value),
                    'department', 'timesheet_approver_member_id' => $value !== null ? (string) $value : null,
                    default => $value !== null ? (int) $value : null,
                };
            }
            /** @var MemberSettings $fields */
            $changes[(string) $item['id']] = $fields;
        }

        return $changes;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(): array
    {
        $items = $this->input('members');
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter($items, fn (mixed $item): bool => is_array($item) && isset($item['id'])));
    }

    private function memberRule(): ExistsEloquent
    {
        return ExistsEloquent::make(Member::class, null, function (Builder $builder): Builder {
            /** @var Builder<Member> $builder */
            return $builder->whereBelongsTo($this->organization, 'organization');
        })->uuid();
    }
}
