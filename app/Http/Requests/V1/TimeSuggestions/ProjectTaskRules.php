<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\TimeSuggestions;

use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ConditionalRules;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * Rules for a project + task pair the member can track time to (same visibility as creating a time entry).
 *
 * @property Organization|null $organization Organization from model binding
 */
trait ProjectTaskRules
{
    /**
     * @return array<string, array<string|ConditionalRules|ExistsEloquent>>
     */
    protected function projectTaskRules(): array
    {
        return [
            // ID of a project of the organization that the member can track time to
            'project_id' => [
                'required',
                'string',
                ExistsEloquent::make(Project::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Project> $builder */
                    $builder = $builder->whereBelongsTo($this->organization, 'organization')->whereNull('archived_at');
                    $permissionStore = app(PermissionStore::class);
                    if ($this->organization !== null
                        && ! $permissionStore->has($this->organization, 'time-entries:create:all')
                        && ! $permissionStore->has($this->organization, 'projects:view:all')) {
                        $builder = $builder->visibleByEmployee(Auth::user());
                    }

                    return $builder;
                })->uuid(),
            ],
            // ID of a task of the project, null for the project without a task
            'task_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(Task::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Task> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
                $this->taskBelongsToProjectRule($this->organization, 'project_id'),
            ],
        ];
    }
}
