<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Enums\PlanTrackingCompare;
use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use App\Service\Dto\Resourcing\PlanVsActualFiltersDto;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * A8: plan vs actual report.
 *
 * @property Organization $organization Organization from model binding
 */
class PlanVsActualRequest extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Illuminate\Contracts\Validation\Rule|In>>
     */
    public function rules(): array
    {
        return [
            // Plan to compare with: the latest version (default), the baseline (version 0) or the live plan.
            // A project without that version uses its live plan.
            'compare' => [
                'nullable',
                'string',
                Rule::in(PlanTrackingCompare::values()),
            ],
            // First day of the window (Y-m-d), its whole week counts. Default: no lower limit.
            'from' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // Last day of the window (Y-m-d), its whole week counts. Default: today.
            'to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:from',
            ],
            // Filter: only projects of these clients
            'client_ids' => [
                'nullable',
                'array',
            ],
            'client_ids.*' => [
                'string',
                ExistsEloquent::make(Client::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Client> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
            ],
            // Filter: only these projects
            'project_ids' => [
                'nullable',
                'array',
            ],
            'project_ids.*' => [
                'string',
                ExistsEloquent::make(Project::class, null, function (Builder $builder): Builder {
                    /** @var Builder<Project> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization');
                })->uuid(),
            ],
            // Include archived projects (default false)
            'include_archived' => [
                'string',
                'in:true,false',
            ],
            // Include projects without plan lines or plan versions (default false)
            'include_without_plan' => [
                'string',
                'in:true,false',
            ],
        ];
    }

    public function getFilters(): PlanVsActualFiltersDto
    {
        $compare = $this->input('compare');
        $from = $this->input('from');
        $to = $this->input('to');

        return new PlanVsActualFiltersDto(
            compare: is_string($compare) && $compare !== '' ? PlanTrackingCompare::from($compare) : PlanTrackingCompare::Latest,
            from: is_string($from) && $from !== '' ? $from : null,
            to: is_string($to) && $to !== '' ? $to : null,
            clientIds: $this->idList('client_ids'),
            projectIds: $this->idList('project_ids'),
            includeArchived: $this->input('include_archived') === 'true',
            includeWithoutPlan: $this->input('include_without_plan') === 'true',
        );
    }

    /**
     * @return list<string>|null
     */
    private function idList(string $key): ?array
    {
        $input = $this->input($key);
        if (! is_array($input) || count($input) === 0) {
            return null;
        }

        return array_values(array_map(fn (mixed $id): string => (string) $id, $input));
    }
}
