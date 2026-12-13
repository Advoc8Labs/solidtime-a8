<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeSuggestions;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * @property Organization $organization Organization from model binding
 */
class TimeSuggestionIndexRequest extends BaseFormRequest
{
    /**
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // Any day of the week whose plan lines are the scheduled suggestions (Y-m-d). Defaults to today in the timezone of the user.
            'week' => [
                'nullable',
                'date_format:Y-m-d',
            ],
        ];
    }

    public function getWeek(): ?Carbon
    {
        $week = $this->input('week');
        if (! is_string($week) || $week === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $week, 'UTC')?->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
