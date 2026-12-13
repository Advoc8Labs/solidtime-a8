<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeSuggestions;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class TimeSuggestionPinStoreRequest extends BaseFormRequest
{
    use ProjectTaskRules;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return $this->projectTaskRules();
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
