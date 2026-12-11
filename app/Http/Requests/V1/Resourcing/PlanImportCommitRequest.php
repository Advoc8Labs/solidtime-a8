<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Service\Resourcing\PlanImportService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanImportCommitRequest extends BaseFormRequest
{
    use ResourcingRules;

    public const int MAX_ROWS = 500;

    public const int MAX_WEEKS_PER_ROW = 260;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|ExistsEloquent|In|Closure>>
     */
    public function rules(): array
    {
        return [
            // Rows of the checked preview
            'rows' => [
                'required',
                'array',
                'min:1',
                'max:'.self::MAX_ROWS,
            ],
            // Name in the sheet (only for messages)
            'rows.*.name' => [
                'nullable',
                'string',
                'max:255',
            ],
            // Person the row is planned for. Required without role_label.
            'rows.*.member_id' => [
                'nullable',
                'string',
                'required_without:rows.*.role_label',
                $this->memberInOrganizationRule(),
            ],
            // Role of a role-only line, used without member_id. Required without member_id.
            'rows.*.role_label' => [
                'nullable',
                'string',
                'max:255',
                'required_without:rows.*.member_id',
            ],
            // Planned seconds by week: keys are mondays (Y-m-d), values 0 to 604800
            'rows.*.weeks' => [
                'present',
                'array',
                'max:'.self::MAX_WEEKS_PER_ROW,
                $this->weekMapRule(),
            ],
            'rows.*.weeks.*' => [
                'integer',
                'min:0',
                'max:'.PlanImportService::MAX_SECONDS_PER_WEEK,
            ],
            // add (default): add the hours to existing lines of the same person; replace: replace the weeks of those lines
            'mode' => [
                'nullable',
                'string',
                Rule::in([PlanImportService::MODE_ADD, PlanImportService::MODE_REPLACE]),
            ],
        ];
    }

    /**
     * Every key of the week map has to be a monday (Y-m-d).
     *
     * @return Closure(string, mixed, Closure): void
     */
    private function weekMapRule(): Closure
    {
        $mondayRule = $this->mondayRule();

        return function (string $attribute, mixed $value, Closure $fail) use ($mondayRule): void {
            if (! is_array($value)) {
                return;
            }
            foreach (array_keys($value) as $key) {
                $key = (string) $key;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $key) !== 1 || ! checkdate((int) substr($key, 5, 2), (int) substr($key, 8, 2), (int) substr($key, 0, 4))) {
                    $fail('The keys of '.$attribute.' have to be dates (Y-m-d).');

                    return;
                }
                $mondayRule($attribute.'.'.$key, $key, $fail);
            }
        };
    }

    public function getMode(): string
    {
        return $this->input('mode') === PlanImportService::MODE_REPLACE ? PlanImportService::MODE_REPLACE : PlanImportService::MODE_ADD;
    }

    /**
     * @return list<array{member_id: string|null, role_label: string|null, weeks: array<string, int>}>
     */
    public function getLines(): array
    {
        /** @var array<int, array{member_id?: string|null, role_label?: string|null, weeks: array<string, int|string>}> $rows */
        $rows = $this->input('rows');
        $lines = [];
        foreach ($rows as $row) {
            $memberId = isset($row['member_id']) && $row['member_id'] !== '' ? (string) $row['member_id'] : null;
            $roleLabel = isset($row['role_label']) && trim((string) $row['role_label']) !== '' ? trim((string) $row['role_label']) : null;
            $weeks = [];
            foreach ($row['weeks'] as $weekKey => $seconds) {
                $weeks[(string) $weekKey] = (int) $seconds;
            }
            $lines[] = [
                'member_id' => $memberId,
                'role_label' => $memberId === null ? $roleLabel : null,
                'weeks' => $weeks,
            ];
        }

        return $lines;
    }
}
