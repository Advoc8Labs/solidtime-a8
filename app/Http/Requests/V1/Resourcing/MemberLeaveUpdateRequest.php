<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\LeaveKind;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\MemberLeave;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * @property Organization $organization Organization from model binding
 */
class MemberLeaveUpdateRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     * If only one of the two dates is sent, it is checked against the stored other date.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule>>
     */
    public function rules(): array
    {
        $leave = $this->route('leave');
        $storedLeave = $leave instanceof MemberLeave ? $leave : null;

        $startsOnRules = [
            'sometimes',
            'required',
            'date_format:Y-m-d',
        ];
        if (! $this->has('ends_on') && $storedLeave !== null) {
            $startsOnRules[] = 'before_or_equal:'.$storedLeave->ends_on->toDateString();
        }

        $endsOnRules = [
            'sometimes',
            'required',
            'date_format:Y-m-d',
        ];
        if ($this->has('starts_on')) {
            $endsOnRules[] = 'after_or_equal:starts_on';
        } elseif ($storedLeave !== null) {
            $endsOnRules[] = 'after_or_equal:'.$storedLeave->starts_on->toDateString();
        }

        return [
            // First day of the leave (format: Y-m-d), included
            'starts_on' => $startsOnRules,
            // Last day of the leave (format: Y-m-d), included. Has to be on or after starts_on.
            'ends_on' => $endsOnRules,
            // Kind of the leave (holiday, sick, other)
            'kind' => [
                'sometimes',
                'required',
                'string',
                Rule::enum(LeaveKind::class),
            ],
            // Optional note
            'note' => [
                'nullable',
                'string',
                'max:500',
            ],
        ];
    }

    public function getStartsOn(): Carbon
    {
        return Carbon::parse((string) $this->input('starts_on'))->startOfDay();
    }

    public function getEndsOn(): Carbon
    {
        return Carbon::parse((string) $this->input('ends_on'))->startOfDay();
    }

    public function getKind(): LeaveKind
    {
        return LeaveKind::from($this->input('kind'));
    }

    public function getNote(): ?string
    {
        $note = $this->input('note');
        if ($note === null) {
            return null;
        }
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }
}
