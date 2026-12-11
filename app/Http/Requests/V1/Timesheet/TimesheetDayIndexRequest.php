<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * @property Organization $organization Organization from model binding
 */
class TimesheetDayIndexRequest extends BaseFormRequest
{
    /**
     * Longest range that can be read at once, in days
     */
    public const int MAX_DAYS = 62;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // First day (Y-m-d)
            'start' => [
                'required',
                'date_format:Y-m-d',
            ],
            // Last day (Y-m-d), at most 62 days after start
            'end' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:start',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $start = $this->input('start');
                    if (! is_string($start) || ! is_string($value)) {
                        return;
                    }
                    try {
                        $days = Carbon::parse($start)->diffInDays(Carbon::parse($value));
                    } catch (\Throwable) {
                        return;
                    }
                    if ($days >= self::MAX_DAYS) {
                        $fail('The range can be at most '.self::MAX_DAYS.' days.');
                    }
                },
            ],
        ];
    }

    public function getStart(): string
    {
        return (string) $this->input('start');
    }

    public function getEnd(): string
    {
        return (string) $this->input('end');
    }
}
