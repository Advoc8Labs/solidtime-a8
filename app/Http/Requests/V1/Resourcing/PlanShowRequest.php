<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Service\Resourcing\WeekService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanShowRequest extends BaseFormRequest
{
    use ResourcingRules;

    public const int MAX_WEEKS = 104;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // First visible week (any day of it, Y-m-d). Defaults to the project start, or the current week.
            'from' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last visible week (any day of it, Y-m-d). Defaults to the project end, or 12 weeks after the first visible week. At most 104 weeks are visible.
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
}
