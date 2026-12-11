<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanCellsRequest extends BaseFormRequest
{
    use ResourcingRules;

    public const int MAX_CELLS = 2000;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|\Closure>>
     */
    public function rules(): array
    {
        return [
            // Cells to set. A cell with 0 seconds is removed. If the same cell is in the list more than once, the last one wins.
            'cells' => [
                'required',
                'array',
                'min:1',
                'max:'.self::MAX_CELLS,
            ],
            // ID of the plan line, it has to belong to the project
            'cells.*.allocation_id' => [
                'required',
                'string',
                'uuid',
            ],
            // Monday of the week (Y-m-d)
            'cells.*.week_start' => [
                'bail',
                'required',
                'date_format:Y-m-d',
                $this->mondayRule(),
            ],
            // Planned seconds in the week, 0 removes the cell
            'cells.*.seconds' => [
                'required',
                'integer',
                'min:0',
                'max:604800',
            ],
        ];
    }

    /**
     * @return list<array{allocation_id: string, week_start: string, seconds: int}>
     */
    public function getCells(): array
    {
        $cells = [];
        /** @var array<int, array{allocation_id: string, week_start: string, seconds: int|string}> $input */
        $input = $this->input('cells');
        foreach ($input as $cell) {
            $cells[] = [
                'allocation_id' => (string) $cell['allocation_id'],
                'week_start' => (string) $cell['week_start'],
                'seconds' => (int) $cell['seconds'],
            ];
        }

        return $cells;
    }
}
