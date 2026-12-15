<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Days to approve or return
 *
 * @property Organization $organization Organization from model binding
 */
class TimesheetApprovalDecisionRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // IDs of the timesheet days
            'day_ids' => [
                'required',
                'array',
                'min:1',
                'max:200',
            ],
            'day_ids.*' => [
                'required',
                'string',
                'uuid',
                'distinct',
            ],
            // Comment for the member, used when reopening days (optional) and returning days (required there)
            'comment' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function getDayIds(): array
    {
        /** @var array<int, string> $ids */
        $ids = $this->input('day_ids');

        return array_values($ids);
    }

    public function getComment(): ?string
    {
        $comment = $this->input('comment');
        if (! is_string($comment)) {
            return null;
        }
        $comment = trim($comment);

        return $comment === '' ? null : $comment;
    }
}
