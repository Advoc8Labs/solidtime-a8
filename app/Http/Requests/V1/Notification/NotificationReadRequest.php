<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Notification;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class NotificationReadRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // IDs of the notifications to mark as read. Leave out to mark all notifications of the organization as read.
            'ids' => [
                'nullable',
                'array',
                'max:100',
            ],
            'ids.*' => [
                'string',
                'uuid',
            ],
        ];
    }

    /**
     * @return array<int, string>|null
     */
    public function getIds(): ?array
    {
        /** @var array<int, string>|null $ids */
        $ids = $this->input('ids');

        return $ids !== null ? array_values($ids) : null;
    }
}
