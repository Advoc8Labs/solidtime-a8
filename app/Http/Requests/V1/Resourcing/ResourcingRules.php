<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Models\Member;
use App\Models\Organization;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
trait ResourcingRules
{
    /**
     * Fails if the value is a date that is not a monday (weeks are stored as the date of their monday, D13).
     *
     * @return Closure(string, mixed, Closure): void
     */
    protected function mondayRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            try {
                $date = Carbon::createFromFormat('Y-m-d', $value, 'UTC');
            } catch (InvalidFormatException) {
                // The date_format rule reports invalid dates
                return;
            }
            if ($date === null || $date->format('Y-m-d') !== $value) {
                // The date_format rule reports invalid dates
                return;
            }
            if ($date->dayOfWeekIso !== 1) {
                $fail('The '.$attribute.' has to be a monday.');
            }
        };
    }

    /**
     * The member has to belong to the organization. Placeholder members can be planned too.
     */
    protected function memberInOrganizationRule(): ExistsEloquent
    {
        return ExistsEloquent::make(Member::class, null, function (Builder $builder): Builder {
            /** @var Builder<Member> $builder */
            return $builder->whereBelongsTo($this->organization, 'organization');
        })->uuid();
    }

    protected function dateInput(string $key): ?Carbon
    {
        $value = $this->input($key);
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', (string) $value, 'UTC')?->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
