<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Korridor\LaravelModelValidationRules\Rules\UniqueEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class HolidayStoreRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|Rule>>
     */
    public function rules(): array
    {
        return [
            // Date of the holiday (format: Y-m-d), an organization can only have one holiday per date
            'date' => [
                // The uniqueness query must only run with a valid date
                'bail',
                'required',
                'date_format:Y-m-d',
                UniqueEloquent::make(OrganizationHoliday::class, 'date', function (Builder $builder): Builder {
                    /** @var Builder<OrganizationHoliday> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->withCustomTranslation('validation.holiday_date_already_exists'),
            ],
            // Name of the holiday (example: "Christmas Day")
            'name' => [
                'required',
                'string',
                'max:255',
            ],
        ];
    }

    public function getDate(): Carbon
    {
        return Carbon::parse((string) $this->input('date'))->startOfDay();
    }

    public function getName(): string
    {
        return trim((string) $this->input('name'));
    }
}
