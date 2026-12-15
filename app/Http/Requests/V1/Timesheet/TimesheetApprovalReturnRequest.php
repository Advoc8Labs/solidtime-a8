<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Timesheet;

use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Days to return to their member, with a comment that says what needs fixing
 *
 * A8: unlike approving and reopening, returning requires a comment, so the member knows what to fix.
 *
 * @property Organization $organization Organization from model binding
 */
class TimesheetApprovalReturnRequest extends TimesheetApprovalDecisionRequest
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
            // What needs fixing, for the member (they get it by email). Required.
            'comment' => [
                'required',
                'string',
                'max:1000',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'comment.required' => __('Add a comment that says what needs fixing. The person gets it by email.'),
        ];
    }

    public function getComment(): string
    {
        $comment = parent::getComment();
        if ($comment === null) {
            throw new \LogicException('The validation requires a comment.');
        }

        return $comment;
    }
}
