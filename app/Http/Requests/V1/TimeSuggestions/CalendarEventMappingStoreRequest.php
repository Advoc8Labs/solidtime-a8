<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeSuggestions;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class CalendarEventMappingStoreRequest extends BaseFormRequest
{
    use ProjectTaskRules;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            // Title of the calendar event
            'title' => ['present', 'nullable', 'string', 'max:5000'],
            // Emails of the attendees. Your own email is ignored.
            'attendees' => ['nullable', 'array', 'max:100'],
            'attendees.*' => ['string', 'max:320'],
            ...$this->projectTaskRules(),
        ];
    }

    public function getTitle(): string
    {
        return (string) $this->input('title', '');
    }

    /**
     * @return list<string>
     */
    public function getAttendees(): array
    {
        return array_values(array_map('strval', (array) $this->input('attendees', [])));
    }

    public function getProjectId(): string
    {
        return (string) $this->input('project_id');
    }

    public function getTaskId(): ?string
    {
        $taskId = $this->input('task_id');

        return is_string($taskId) ? $taskId : null;
    }
}
