<?php

declare(strict_types=1);

namespace App\Service\Resourcing;

use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;

/**
 * Imports a plan from an export of the estimate sheet ("People Time - Hours Calculator"), and copies a plan from
 * another project.
 *
 * The sheet has one header row with a name column (Person, Name, Role or Who) and week columns. Week headers are
 * dates (2027-01-04, 1/4/2027, 4/1/2027, Jan 4, 4 Jan 2027, …) or relative weeks (W1, Week 2, …) counted from a first
 * week. Total, rate and similar columns are ignored. Every row below the header is a person or a role with hours per
 * week. The estimate calculator layout (a "Weekly HRS" column in every week block, week dates in a row above, sections
 * with ROLE and TEAM MEMBER columns, subtotal rows and onsite rows in days) is recognised and read on its own, see
 * parseHoursCalculator(). Parsing never writes anything: it returns a preview, which the user checks (and maps names to members) before
 * it is committed.
 *
 * @phpstan-type ImportCandidate array{member_id: string, member_name: string, job_title: string|null}
 * @phpstan-type ImportMatch array{status: 'matched'|'unmatched'|'ambiguous', member_id: string|null, member_name: string|null, matched_by: 'name'|'job_title'|'first_name'|null, candidates: list<ImportCandidate>}
 * @phpstan-type ImportPreviewRow array{row: int, name: string, role: string|null, role_label: string, match: ImportMatch, weeks: array<string, int>, total_seconds: int}
 * @phpstan-type ImportError array{row: int|null, message: string}
 * @phpstan-type ImportCheck array{level: 'error'|'warning'|'ok', code: string, row: int|null, message: string}
 * @phpstan-type ImportPreview array{header_row: int|null, rows: list<ImportPreviewRow>, weeks: list<string>, errors: list<ImportError>, checks: list<ImportCheck>}
 * @phpstan-type ImportLine array{member_id: string|null, role_label: string|null, weeks: array<string, int>}
 */
class PlanImportService
{
    public const string DATE_FORMAT_MDY = 'mdy';

    public const string DATE_FORMAT_DMY = 'dmy';

    public const string MODE_ADD = 'add';

    public const string MODE_REPLACE = 'replace';

    /**
     * Most seconds a cell can hold (a whole week, like the cells endpoint).
     */
    public const int MAX_SECONDS_PER_WEEK = 604800;

    /**
     * Rows that are searched for the header row.
     */
    private const int HEADER_SEARCH_ROWS = 30;

    /**
     * Hours of an onsite day in the estimate calculator, unless the sheet has an "FTE Weekly Hours" assumption.
     */
    public const int CALCULATOR_HOURS_PER_DAY = 8;

    /**
     * Team member cells of the estimate calculator that are not a person (the row becomes a role line).
     */
    private const array CALCULATOR_NO_PERSON = ['freelance', 'freelancer', 'tbd', 'tbc', 'tba', 'n/a', 'na', '-', 'open', 'hire'];

    /**
     * Words of a header cell that make it the name column. "role" makes it the role column.
     */
    private const array PERSON_HEADER_WORDS = ['person', 'people', 'name', 'who', 'member', 'staff', 'resource', 'team'];

    private const array ROLE_HEADER_WORDS = ['role', 'position', 'discipline'];

    /**
     * Words of a header cell that make it a column to ignore without an error (totals, rates, money, notes).
     */
    private const array IGNORED_HEADER_WORDS = [
        'total', 'totals', 'sum', 'subtotal', 'rate', 'rates', 'cost', 'costs', 'price', 'amount', 'fee', 'fees',
        'budget', 'margin', 'value', 'note', 'notes', 'comment', 'comments', 'bill', 'billable',
    ];

    private const array MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    public function __construct(
        private readonly WeekService $weekService,
        private readonly AllocationService $allocationService,
    ) {}

    /**
     * Parses a CSV export of the sheet into a preview. Nothing is saved.
     *
     * @param  string  $dateFormat  Order of numeric dates like 4/1/2027: mdy (default) or dmy
     * @param  CarbonInterface|null  $firstWeek  Week of the W1 column, and a hint for the year of dates without a year
     * @return ImportPreview
     */
    public function parse(Organization $organization, string $csv, string $dateFormat = self::DATE_FORMAT_MDY, ?CarbonInterface $firstWeek = null): array
    {
        return $this->parseTable($organization, $this->csvTable($csv), $dateFormat, $firstWeek);
    }

    /**
     * Parses the first sheet of an XLSX file (with a header row) into a preview. Nothing is saved.
     * Date headers that are real spreadsheet dates are read as dates, formulas are calculated.
     *
     * @return ImportPreview
     */
    public function parseSpreadsheet(Organization $organization, string $path, string $dateFormat = self::DATE_FORMAT_MDY, ?CarbonInterface $firstWeek = null): array
    {
        try {
            $table = $this->spreadsheetTable($path);
        } catch (\Throwable) {
            return [
                'header_row' => null,
                'rows' => [],
                'weeks' => [],
                'errors' => [['row' => null, 'message' => 'The file could not be read as a spreadsheet. Export the sheet as CSV and try again.']],
                'checks' => [],
            ];
        }

        return $this->parseTable($organization, $table, $dateFormat, $firstWeek);
    }

    /**
     * Parses a table of cells (rows of strings, the first row is row 1) into a preview.
     *
     * @param  list<list<string>>  $table
     * @return ImportPreview
     */
    public function parseTable(Organization $organization, array $table, string $dateFormat = self::DATE_FORMAT_MDY, ?CarbonInterface $firstWeek = null): array
    {
        $calculator = $this->parseHoursCalculator($organization, $table, $dateFormat, $firstWeek);
        if ($calculator !== null) {
            return $calculator;
        }

        $errors = [];
        $header = $this->findHeader($table, $dateFormat, $firstWeek);
        if ($header === null) {
            return [
                'header_row' => null,
                'rows' => [],
                'weeks' => [],
                'errors' => [['row' => null, 'message' => 'No header row found. The sheet needs a column called Person, Name, Role or Who, followed by one column per week.']],
                'checks' => [],
            ];
        }
        [$headerIndex, $nameColumn, $roleColumn] = $header;
        $headerRow = $headerIndex + 1;

        $weekColumns = $this->weekColumns($table[$headerIndex], [$nameColumn, $roleColumn], $dateFormat, $firstWeek, $headerRow, $errors);
        if (count($weekColumns) === 0) {
            $errors[] = ['row' => $headerRow, 'message' => 'The header row has no week columns. Week headers have to be dates (like 2027-01-04, 1/4/2027 or Jan 4) or weeks (W1, W2, …).'];

            return ['header_row' => $headerRow, 'rows' => [], 'weeks' => [], 'errors' => $errors, 'checks' => []];
        }

        $totalColumn = $this->totalColumn($table[$headerIndex], array_keys($weekColumns));
        /** @var list<array{row: int, name: string, kind: 'row'|'subtotal'|'no_weeks'|'overall', in_days: bool, sheet: float, parsed: float}> $totals */
        $totals = [];

        $matcher = $this->memberMatcher($organization);
        $rows = [];
        $count = count($table);
        for ($index = $headerIndex + 1; $index < $count; $index++) {
            $cells = $table[$index];
            $rowNumber = $index + 1;
            $name = $this->cleanText($cells[$nameColumn] ?? '');
            $role = $roleColumn !== null ? $this->cleanText($cells[$roleColumn] ?? '') : null;
            $label = $name !== '' ? $name : ($role ?? '');
            if ($this->isEmptyRow($cells) || $this->isTotalLabel($label)) {
                continue;
            }

            $weeks = [];
            foreach ($weekColumns as $column => $weekKey) {
                $text = $cells[$column] ?? '';
                $seconds = $this->parseHours($text);
                if ($seconds === null) {
                    $errors[] = ['row' => $rowNumber, 'message' => sprintf('Column %s: "%s" is not a number of hours, the cell was skipped.', $this->columnName($column), $this->cleanText($text))];

                    continue;
                }
                if ($seconds < 0) {
                    $errors[] = ['row' => $rowNumber, 'message' => sprintf('Column %s: negative hours were skipped.', $this->columnName($column))];

                    continue;
                }
                if ($seconds === 0) {
                    continue;
                }
                $weeks[$weekKey] = ($weeks[$weekKey] ?? 0) + $seconds;
            }
            ksort($weeks);
            foreach ($weeks as $weekKey => $seconds) {
                if ($seconds > self::MAX_SECONDS_PER_WEEK) {
                    $errors[] = ['row' => $rowNumber, 'message' => sprintf('Week of %s has more hours than a week has, the week was skipped.', $weekKey)];
                    unset($weeks[$weekKey]);
                }
            }
            if (count($weeks) === 0) {
                continue;
            }
            if ($label === '') {
                $errors[] = ['row' => $rowNumber, 'message' => 'The row has hours but no name, it was skipped.'];

                continue;
            }

            $rows[] = [
                'row' => $rowNumber,
                'name' => $label,
                'role' => $role === '' ? null : $role,
                'role_label' => $role !== null && $role !== '' ? $role : $label,
                'match' => $name !== '' ? $matcher($name) : $this->unmatched(),
                'weeks' => $weeks,
                'total_seconds' => array_sum($weeks),
            ];
            $sheetTotal = $totalColumn !== null ? $this->sheetNumber($cells[$totalColumn] ?? '') : null;
            if ($sheetTotal !== null) {
                $totals[] = ['row' => $rowNumber, 'name' => $label, 'kind' => 'row', 'in_days' => false, 'sheet' => $sheetTotal, 'parsed' => array_sum($weeks) / 3600];
            }
        }
        $checks = $this->totalChecks($totals, self::CALCULATOR_HOURS_PER_DAY);

        $weekKeys = array_values(array_unique(array_values($weekColumns)));
        sort($weekKeys);

        return ['header_row' => $headerRow, 'rows' => $rows, 'weeks' => $weekKeys, 'errors' => $errors, 'checks' => $checks];
    }

    /**
     * Reads the "People Time - Hours Calculator" tab of the estimate sheet. Null if the table does not have its layout.
     *
     * Layout: a row with a "Weekly HRS" cell in every week block (week blocks are "Weekly %", "Weekly HRS",
     * "Weekly $$$" and a spacer), the week's date in a row above it at the start of the block (or "WEEK n", counted
     * from the first week), and sections of rows with a ROLE and a TEAM MEMBER column. Subtotal and total rows are
     * skipped. Rows below a "DAY RATE(S)" or "DAYS" marker (onsite days) are in days, not hours, until the next subtotal
     * or section: a day is the "FTE Weekly Hours" assumption ÷ 5, or 8 hours. Rows for the same person (e.g. their
     * hours and their onsite days) stay separate in the preview and are summed when committed. A team member like
     * "Casey (EP)" is matched as "Casey"; "Freelance" or an empty team member makes a role line labelled with the role.
     *
     * @param  list<list<string>>  $table
     * @return ImportPreview|null
     */
    public function parseHoursCalculator(Organization $organization, array $table, string $dateFormat = self::DATE_FORMAT_MDY, ?CarbonInterface $firstWeek = null): ?array
    {
        // The row with "Weekly HRS" in every week block
        $labelsIndex = null;
        $hoursColumns = [];
        $limit = min(count($table), self::HEADER_SEARCH_ROWS);
        for ($index = 0; $index < $limit; $index++) {
            $columns = [];
            foreach ($table[$index] as $column => $cell) {
                if ($this->normalize($cell) === 'weekly hrs' || $this->normalize($cell) === 'weekly hours') {
                    $columns[] = $column;
                }
            }
            if (count($columns) >= 2) {
                $labelsIndex = $index;
                $hoursColumns = $columns;

                break;
            }
        }
        if ($labelsIndex === null) {
            return null;
        }
        $headerRow = $labelsIndex + 1;
        $errors = [];

        // Name and role columns: from the first section header (a row with TEAM MEMBER and ROLE)
        $nameColumn = null;
        $roleColumn = null;
        $countAll = count($table);
        for ($index = 0; $index < $countAll && $nameColumn === null; $index++) {
            if ($this->isCalculatorSectionHeader($table[$index])) {
                foreach ($table[$index] as $column => $cell) {
                    $text = $this->normalize($cell);
                    if ($text === 'team member' || $text === 'team members') {
                        $nameColumn = $column;
                    } elseif ($text === 'role' && $roleColumn === null) {
                        $roleColumn = $column;
                    }
                }
            }
        }
        if ($nameColumn === null || $roleColumn === null) {
            return [
                'header_row' => $headerRow,
                'rows' => [],
                'weeks' => [],
                'errors' => [['row' => $headerRow, 'message' => 'This looks like the hours calculator, but no section header with ROLE and TEAM MEMBER columns was found.']],
                'checks' => [],
            ];
        }

        // Week of every "Weekly HRS" column: the date at the start of its block, in the row above with the most dates
        $dateIndex = null;
        $dateCount = 0;
        for ($index = max(0, $labelsIndex - 10); $index < $labelsIndex; $index++) {
            $count = 0;
            foreach ($table[$index] as $cell) {
                $parsed = $this->cleanText($cell) !== '' && preg_match('/\d/', $cell) === 1 ? $this->parseWeekHeader($cell, $dateFormat) : null;
                if ($parsed !== null && isset($parsed['week'])) {
                    $count++;
                }
            }
            if ($count > $dateCount) {
                $dateIndex = $index;
                $dateCount = $count;
            }
        }
        // Without dates: "WEEK n" counted from the first week, or the "Project Week Start (Date)" of the sheet
        $firstWeek ??= $this->calculatorProjectStart($table, $labelsIndex, $dateFormat);
        $relativeIndex = null;
        for ($index = max(0, $labelsIndex - 10); $index < $labelsIndex && $dateCount < 2; $index++) {
            foreach ($table[$index] as $cell) {
                if (preg_match('/^week\s*\d{1,3}$/i', $this->cleanText($cell)) === 1) {
                    $relativeIndex = $index;

                    break 2;
                }
            }
        }
        $weekColumns = [];
        $previousWeek = null;
        foreach ($hoursColumns as $hoursColumn) {
            $week = null;
            for ($column = $hoursColumn; $column >= max(0, $hoursColumn - 3) && $week === null; $column--) {
                $candidates = [];
                if ($dateCount >= 2 && $dateIndex !== null) {
                    $candidates[] = [$dateIndex, null];
                } elseif ($relativeIndex !== null) {
                    $candidates[] = [$relativeIndex, $firstWeek];
                }
                foreach ($candidates as [$rowIndex, $first]) {
                    $cell = $table[$rowIndex][$column] ?? '';
                    if ($this->cleanText($cell) === '') {
                        continue;
                    }
                    $parsed = $this->parseWeekHeader($cell, $dateFormat, $first, $previousWeek);
                    if ($parsed !== null && isset($parsed['week'])) {
                        $week = $parsed['week'];
                    } elseif ($parsed !== null) {
                        $errors[] = ['row' => $rowIndex + 1, 'message' => sprintf('Column %s: %s', $this->columnName($column), $parsed['error'])];
                    }
                }
            }
            if ($week === null) {
                $errors[] = ['row' => $headerRow, 'message' => sprintf('Column %s: no week date found above this "Weekly HRS" column, it was ignored.', $this->columnName($hoursColumn))];

                continue;
            }
            $weekColumns[$hoursColumn] = $week;
            $previousWeek = $week;
        }
        if (count($weekColumns) === 0) {
            return ['header_row' => $headerRow, 'rows' => [], 'weeks' => [], 'errors' => $errors, 'checks' => []];
        }

        $hoursPerDay = $this->calculatorHoursPerDay($table);
        $matcher = $this->memberMatcher($organization);
        $rows = [];
        $inDays = false;
        $firstWeekColumn = min(array_keys($weekColumns));
        // For the checks: the TOTAL HOURS column of the current section, the sheet's own totals, and the rows since
        // the last subtotal (in the sheet's unit: hours, or days for onsite rows)
        $totalColumn = null;
        $lastTotalColumn = null;
        /** @var list<array{row: int, name: string, kind: 'row'|'subtotal'|'no_weeks'|'overall', in_days: bool, sheet: float, parsed: float}> $totals */
        $totals = [];
        $blockParsed = 0.0;
        $blockRows = 0;
        $blankMembers = [];
        $personRoles = [];
        for ($index = 0; $index <= $labelsIndex; $index++) {
            if ($this->isCalculatorSectionHeader($table[$index])) {
                $totalColumn = $this->totalColumn($table[$index], array_keys($weekColumns)) ?? $totalColumn;
                $lastTotalColumn = $totalColumn;
            }
        }
        for ($index = $labelsIndex + 1; $index < $countAll; $index++) {
            $cells = $table[$index];
            $rowNumber = $index + 1;
            if ($this->isEmptyRow($cells)) {
                continue;
            }
            $role = $this->cleanText($cells[$roleColumn] ?? '');
            $member = $this->cleanText($cells[$nameColumn] ?? '');
            $roleKey = $this->normalize($role);
            if ($this->isCalculatorSectionHeader($cells)) {
                $inDays = false;
                $totalColumn = $this->totalColumn($cells, array_keys($weekColumns));
                $lastTotalColumn = $totalColumn ?? $lastTotalColumn;
                $blockParsed = 0.0;
                $blockRows = 0;

                continue;
            }
            if ($this->isCalculatorWeekTotalsRow($cells) || preg_match('/^(sub ?total|total|overall|grand total)\b/', $roleKey) === 1) {
                $sheetTotal = $totalColumn !== null ? $this->sheetNumber($cells[$totalColumn] ?? '') : null;
                if (preg_match('/^sub ?total\b/', $roleKey) === 1) {
                    if ($sheetTotal !== null && $blockRows > 0) {
                        $totals[] = ['row' => $rowNumber, 'name' => $role, 'kind' => 'subtotal', 'in_days' => $inDays, 'sheet' => $sheetTotal, 'parsed' => $blockParsed];
                    }
                    $blockParsed = 0.0;
                    $blockRows = 0;
                } elseif (preg_match('/^(overall|grand total)\b/', $roleKey) === 1) {
                    // Below the last section, whose total column may be another one (the misc roles)
                    $overall = $lastTotalColumn !== null ? $this->sheetNumber($cells[$lastTotalColumn] ?? '') : null;
                    if ($overall !== null) {
                        $totals[] = ['row' => $rowNumber, 'name' => $role, 'kind' => 'overall', 'in_days' => false, 'sheet' => $overall, 'parsed' => 0.0];
                    }
                }
                $inDays = false;

                continue;
            }
            // A marker row starts the onsite rows, which are in days
            foreach ($cells as $column => $cell) {
                $text = $this->normalize($cell);
                if (($column >= $firstWeekColumn && $text === 'days') || ($column < $firstWeekColumn && ($text === 'day rate' || $text === 'day rates'))) {
                    $inDays = true;
                }
            }

            // Rows without a role or team member are the calculator's own week totals
            if ($role === '' && $member === '') {
                continue;
            }

            $weeks = [];
            $rowUnits = 0.0;
            foreach ($weekColumns as $column => $weekKey) {
                $text = $cells[$column] ?? '';
                if ($this->normalize($text) === 'days' || $this->normalize($text) === 'hours') {
                    continue;
                }
                $seconds = $this->parseHours($text);
                if ($seconds === null) {
                    $errors[] = ['row' => $rowNumber, 'message' => sprintf('Column %s: "%s" is not a number, the cell was skipped.', $this->columnName($column), $this->cleanText($text))];

                    continue;
                }
                if ($seconds <= 0) {
                    continue;
                }
                $rowUnits += $seconds / 3600;
                if ($inDays) {
                    // Days to hours, still rounded to whole minutes
                    $seconds = ((int) round($seconds * $hoursPerDay / 60)) * 60;
                }
                $weeks[$weekKey] = ($weeks[$weekKey] ?? 0) + $seconds;
            }
            ksort($weeks);
            foreach ($weeks as $weekKey => $seconds) {
                if ($seconds > self::MAX_SECONDS_PER_WEEK) {
                    $errors[] = ['row' => $rowNumber, 'message' => sprintf('Week of %s has more hours than a week has, the week was skipped.', $weekKey)];
                    unset($weeks[$weekKey]);
                }
            }
            $sheetTotal = $totalColumn !== null ? $this->sheetNumber($cells[$totalColumn] ?? '') : null;
            $label = $member !== '' ? $member : $role;
            $name = $inDays ? $label.' (onsite days)' : $label;
            if (count($weeks) === 0) {
                // A row the sheet counts (a total above 0) that has no hours in its weeks would be lost without a word
                if ($sheetTotal !== null && $sheetTotal > 0 && ! str_starts_with($roleKey, 'example')) {
                    $totals[] = ['row' => $rowNumber, 'name' => $name, 'kind' => 'no_weeks', 'in_days' => $inDays, 'sheet' => $sheetTotal, 'parsed' => 0.0];
                }

                continue;
            }
            $blockParsed += $rowUnits;
            $blockRows++;
            if ($sheetTotal !== null) {
                $totals[] = ['row' => $rowNumber, 'name' => $name, 'kind' => 'row', 'in_days' => $inDays, 'sheet' => $sheetTotal, 'parsed' => $rowUnits];
            }
            // A row without a role and a team member was skipped above, so this row has a role
            if ($member === '') {
                $blankMembers[] = ['row' => $rowNumber, 'role' => $role, 'in_days' => $inDays];
            }

            $person = $this->calculatorPersonName($member);
            if ($person !== null && $role !== '') {
                $personRoles[mb_strtolower($person)][] = ['row' => $rowNumber, 'name' => $person, 'role' => $role];
            }
            $rows[] = [
                'row' => $rowNumber,
                'name' => $name,
                'role' => $role === '' ? null : $role,
                'role_label' => $role !== '' ? $role : $label,
                'match' => $person !== null ? $matcher($person) : $this->unmatched(),
                'weeks' => $weeks,
                'total_seconds' => array_sum($weeks),
            ];
        }

        $weekKeys = array_values(array_unique(array_values($weekColumns)));
        sort($weekKeys);
        $checks = [
            ...$this->totalChecks($totals, $hoursPerDay, array_sum(array_column($rows, 'total_seconds')) / 3600),
            ...$this->calculatorStructureChecks($blankMembers, $personRoles),
        ];

        return ['header_row' => $headerRow, 'rows' => $rows, 'weeks' => $weekKeys, 'errors' => $errors, 'checks' => $checks];
    }

    /**
     * The column of a header row that holds the sheet's own total hours of a row ("Total", "TOTAL HOURS", …), or null.
     * Week columns are never the total column. "Total hours per person" (the misc roles) is not a total of the row.
     *
     * @param  list<string>  $headerCells
     * @param  list<int>  $weekColumns
     */
    private function totalColumn(array $headerCells, array $weekColumns): ?int
    {
        foreach ($headerCells as $column => $cell) {
            if (in_array($column, $weekColumns, true)) {
                continue;
            }
            if (preg_match('/^(total|totals|sum)( hours| hrs)?$/', $this->normalize($cell)) === 1) {
                return $column;
            }
        }

        return null;
    }

    /**
     * A number the sheet shows in a total cell ("343", "1,149", "3.5", "138 Hours", "12.5 days"). Null if the cell is
     * empty, a dash, money or a percentage.
     */
    private function sheetNumber(string $text): ?float
    {
        $value = $this->normalize($text);
        $value = trim((string) preg_replace('/\s*(hours|hour|hrs|hr|h|days|day)$/u', '', $value));
        if ($value === '' || $value === '-' || $value === '–' || $value === '—' || str_contains($value, '$') || str_contains($value, '%')) {
            return null;
        }
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $value) === 1) {
            return (float) str_replace(',', '', $value);
        }
        $seconds = $this->parseHours($value);

        return $seconds === null ? null : $seconds / 3600;
    }

    /**
     * Compares the sheet's own totals with what was read from the week columns: every row and subtotal with a total,
     * rows that have a total but no hours in their weeks, and the overall total (against all imported hours).
     *
     * @param  list<array{row: int, name: string, kind: 'row'|'subtotal'|'no_weeks'|'overall', in_days: bool, sheet: float, parsed: float}>  $totals
     * @return list<ImportCheck>
     */
    private function totalChecks(array $totals, float $hoursPerDay, ?float $importedHours = null): array
    {
        $checks = [];
        $compared = 0;
        $subtotals = 0;
        $mismatches = 0;
        foreach ($totals as $total) {
            $unit = $total['in_days'] ? 'days' : 'h';
            switch ($total['kind']) {
                case 'row':
                case 'subtotal':
                    $compared++;
                    if ($total['kind'] === 'subtotal') {
                        $subtotals++;
                    }
                    if (abs($total['sheet'] - $total['parsed']) < 0.02) {
                        break;
                    }
                    $mismatches++;
                    $checks[] = $total['kind'] === 'row'
                        ? ['level' => 'error', 'code' => 'total_mismatch', 'row' => $total['row'], 'message' => sprintf(
                            '%s: the sheet\'s total is %s %s, but the weeks add up to %s %s. Check for a week cell that is not a number, or hours in a week without a date.',
                            $total['name'], $this->formatAmount($total['sheet']), $unit, $this->formatAmount($total['parsed']), $unit
                        )]
                        : ['level' => 'error', 'code' => 'subtotal_mismatch', 'row' => $total['row'], 'message' => sprintf(
                            '"%s" is %s %s, but the rows above it add up to %s %s. A row may have been skipped, or the subtotal formula may leave a row out.',
                            $total['name'], $this->formatAmount($total['sheet']), $unit, $this->formatAmount($total['parsed']), $unit
                        )];
                    break;
                case 'no_weeks':
                    $checks[] = ['level' => 'warning', 'code' => 'total_without_weeks', 'row' => $total['row'], 'message' => sprintf(
                        '%s has %s %s in its total but no hours in the week columns, so nothing is imported for it.',
                        $total['name'], $this->formatAmount($total['sheet']), $unit
                    )];
                    break;
                case 'overall':
                    if ($importedHours === null || abs($total['sheet'] - $importedHours) < 0.02) {
                        break;
                    }
                    $checks[] = ['level' => 'warning', 'code' => 'overall_total_mismatch', 'row' => $total['row'], 'message' => sprintf(
                        'The sheet\'s "%s" says %s h, but the rows add up to %s h (onsite days at %s h a day). The import uses the rows, so the sheet\'s total formula may need fixing.',
                        $total['name'], $this->formatAmount($total['sheet']), $this->formatAmount($importedHours), $this->formatAmount($hoursPerDay)
                    )];
                    break;
            }
        }
        if ($compared > 0 && $mismatches === 0) {
            $rowCount = $compared - $subtotals;
            $parts = [sprintf('%d row%s', $rowCount, $rowCount === 1 ? '' : 's')];
            if ($subtotals > 0) {
                $parts[] = sprintf('%d subtotal%s', $subtotals, $subtotals === 1 ? '' : 's');
            }
            array_unshift($checks, ['level' => 'ok', 'code' => 'totals_match', 'row' => null, 'message' => sprintf(
                'The hours of %s match the sheet\'s own totals.', implode(' and ', $parts)
            )]);
        }

        return $checks;
    }

    /**
     * Rows of the calculator without a team member (they become role lines), and people with a different role on
     * different rows.
     *
     * @param  list<array{row: int, role: string, in_days: bool}>  $blankMembers
     * @param  array<string, list<array{row: int, name: string, role: string}>>  $personRoles
     * @return list<ImportCheck>
     */
    private function calculatorStructureChecks(array $blankMembers, array $personRoles): array
    {
        $checks = [];
        foreach ($blankMembers as $blank) {
            $checks[] = ['level' => 'warning', 'code' => 'no_team_member', 'row' => $blank['row'], 'message' => sprintf(
                '%s%s has no team member, so it imports as a role line. Pick the person under "Goes to", or add the name in the sheet.',
                $blank['role'], $blank['in_days'] ? ' (onsite days)' : ''
            )];
        }
        foreach ($personRoles as $entries) {
            $roles = array_unique(array_map(fn (array $entry): string => mb_strtolower($entry['role']), $entries));
            if (count($roles) < 2) {
                continue;
            }
            $parts = array_map(fn (array $entry): string => sprintf('%s (row %d)', $entry['role'], $entry['row']), $entries);
            $checks[] = ['level' => 'warning', 'code' => 'role_differs', 'row' => $entries[0]['row'], 'message' => sprintf(
                '%s has different roles: %s. It only matters for rows that go to role lines; check the sheet.',
                $entries[0]['name'], implode(', ', $parts)
            )];
        }

        return $checks;
    }

    private function formatAmount(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }

    /**
     * Whether a row is a section header of the estimate calculator (it has a TEAM MEMBER or ROLE DETAILS cell).
     *
     * @param  list<string>  $cells
     */
    private function isCalculatorSectionHeader(array $cells): bool
    {
        foreach ($cells as $cell) {
            $text = $this->normalize($cell);
            if ($text === 'team member' || $text === 'team members' || $text === 'role details') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a row labels the calculator's week totals ("Week 1 HRS", "Week 1 $$$").
     *
     * @param  list<string>  $cells
     */
    private function isCalculatorWeekTotalsRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (preg_match('/^week \d+ (hrs|hours|\$)/', $this->normalize($cell)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Name to match from a team member cell: "Casey (EP)" is "Casey", "Petra: pre-pro" and "Petra - lead" are "Petra". Null if the cell is
     * not a person (empty, "Freelance", "TBD").
     */
    private function calculatorPersonName(string $member): ?string
    {
        $name = (string) preg_replace('/\s*\(.*$/u', '', $member);
        $name = (string) preg_replace('/\s*(:|\s[-–—]\s).*$/u', '', $name);
        $name = $this->cleanText($name);
        if ($name === '' || in_array(mb_strtolower($name), self::CALCULATOR_NO_PERSON, true)) {
            return null;
        }

        return $name;
    }

    /**
     * Hours of an onsite day: the "FTE Weekly Hours" assumption of the sheet ÷ 5, or 8.
     *
     * @param  list<list<string>>  $table
     */
    private function calculatorHoursPerDay(array $table): float
    {
        foreach ($table as $cells) {
            foreach ($cells as $column => $cell) {
                if ($this->normalize($cell) !== 'fte weekly hours') {
                    continue;
                }
                $count = count($cells);
                for ($next = $column + 1; $next < $count && $next <= $column + 4; $next++) {
                    $seconds = $this->parseHours($cells[$next]);
                    if ($seconds !== null && $seconds > 0) {
                        return $seconds / 3600 / 5;
                    }
                }
            }
        }

        return self::CALCULATOR_HOURS_PER_DAY;
    }

    /**
     * The "Project Week Start (Date)" of the sheet, above the week labels.
     *
     * @param  list<list<string>>  $table
     */
    private function calculatorProjectStart(array $table, int $labelsIndex, string $dateFormat): ?CarbonInterface
    {
        for ($index = 0; $index < $labelsIndex; $index++) {
            $cells = $table[$index];
            foreach ($cells as $column => $cell) {
                if (! str_starts_with($this->normalize($cell), 'project week start')) {
                    continue;
                }
                $count = count($cells);
                for ($next = $column + 1; $next < $count && $next <= $column + 3; $next++) {
                    $parsed = $this->cleanText($cells[$next]) !== '' ? $this->parseWeekHeader($cells[$next], $dateFormat) : null;
                    if ($parsed !== null && isset($parsed['week'])) {
                        return Carbon::parse($parsed['week'], 'UTC');
                    }
                }
            }
        }

        return null;
    }

    /**
     * Writes imported lines into the plan of the project, in one transaction. A person gets one line: rows for the
     * same person are summed, and go into the person's existing line if there is one. Role rows go into existing role
     * lines with the same label (the first role row into the first such line, and so on), the rest become new lines.
     * Mode "add" adds the hours to the existing weeks, mode "replace" replaces all weeks of the touched lines.
     * An empty project window is set to cover the imported weeks.
     *
     * @param  list<ImportLine>  $lines
     * @return list<string> IDs of the touched lines
     *
     * @throws ValidationException
     */
    public function commit(Project $project, array $lines, string $mode = self::MODE_ADD): array
    {
        $memberIds = array_values(array_unique(array_filter(array_column($lines, 'member_id'), fn (?string $id): bool => $id !== null)));
        $members = Member::query()
            ->whereBelongsTo($project->organization, 'organization')
            ->whereIn('id', $memberIds)
            ->with('user')
            ->get()
            ->keyBy('id');
        if ($members->count() !== count($memberIds)) {
            throw ValidationException::withMessages(['rows' => ['Every member has to belong to the organization of the project.']]);
        }

        $targets = [];
        foreach ($lines as $line) {
            $weeks = [];
            foreach ($line['weeks'] as $weekKey => $seconds) {
                $weeks[$this->normalizedWeekKey((string) $weekKey)] = ($weeks[$this->normalizedWeekKey((string) $weekKey)] ?? 0) + $seconds;
            }
            $targets[] = [
                'member' => $line['member_id'] !== null ? $members->get($line['member_id']) : null,
                'role_label' => $line['role_label'],
                'is_tentative' => false,
                'note' => null,
                'weeks' => $weeks,
            ];
        }

        return $this->applyLines($project, $targets, $mode);
    }

    /**
     * Copies the plan of the source project into the target project. The weeks are moved so that the first planned
     * week of the source lands on $firstWeek (default: the start of the target project). Lines for the same person,
     * and role lines with the same label, are merged like in an import.
     *
     * @param  int|null  $scalePercent  Scales every week (rounded to whole minutes), null or 100 keeps the hours
     * @return list<string> IDs of the touched lines of the target project
     *
     * @throws ValidationException
     */
    public function copyFrom(
        Project $target,
        Project $source,
        ?CarbonInterface $firstWeek = null,
        bool $includeRoles = true,
        ?int $scalePercent = null,
        string $mode = self::MODE_ADD,
    ): array {
        if ($target->is($source)) {
            throw ValidationException::withMessages(['source' => ['A plan can not be copied from the same project.']]);
        }
        /** @var Collection<int, ProjectAllocation> $sourceLines */
        $sourceLines = ProjectAllocation::query()
            ->whereBelongsTo($source, 'project')
            ->with(['weeks', 'member.user'])
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        if (! $includeRoles) {
            $sourceLines = $sourceLines->filter(fn (ProjectAllocation $line): bool => $line->member_id !== null)->values();
        }

        $firstSourceWeek = null;
        foreach ($sourceLines as $line) {
            foreach ($line->weeks as $week) {
                $weekKey = $week->week_start->format(WeekService::DATE_FORMAT);
                if ($firstSourceWeek === null || $weekKey < $firstSourceWeek) {
                    $firstSourceWeek = $weekKey;
                }
            }
        }
        if ($firstSourceWeek === null) {
            throw ValidationException::withMessages(['source' => ['The project has no planned hours to copy.']]);
        }
        $anchor = $firstWeek ?? $target->starts_on;
        if ($anchor === null) {
            throw ValidationException::withMessages(['first_week' => ['Pick the first week, the project has no start date.']]);
        }
        $offset = $this->weekOffset(Carbon::parse($firstSourceWeek, 'UTC'), $anchor);

        $targets = [];
        foreach ($sourceLines as $line) {
            $weeks = [];
            foreach ($line->weeks as $week) {
                $seconds = $scalePercent === null || $scalePercent === 100
                    ? $week->seconds
                    : ((int) round($week->seconds * $scalePercent / 100 / 60)) * 60;
                $weekKey = Carbon::parse($week->week_start->format(WeekService::DATE_FORMAT), 'UTC')->addWeeks($offset)->format(WeekService::DATE_FORMAT);
                $weeks[$weekKey] = $seconds;
            }
            $targets[] = [
                'member' => $line->member,
                'role_label' => $line->member_id === null ? $line->role_label : null,
                'is_tentative' => $line->is_tentative,
                'note' => $line->note,
                'weeks' => $weeks,
            ];
        }

        return $this->applyLines($target, $targets, $mode);
    }

    /**
     * Number of weeks from the week of $from to the week of $to (negative if $to is earlier).
     */
    public function weekOffset(CarbonInterface $from, CarbonInterface $to): int
    {
        $fromMonday = Carbon::parse($this->weekService->weekKey($from), 'UTC');
        $toMonday = Carbon::parse($this->weekService->weekKey($to), 'UTC');

        return intdiv((int) round($fromMonday->diffInDays($toMonday, false)), 7);
    }

    /**
     * Parses hours in a cell to seconds, rounded to whole minutes. Accepts "7.5", "7,5", "1.234,5", "7:30", "7h" and
     * "7.5 hrs". Empty cells, "-" and "0" are 0. Null if the cell is not a number.
     */
    public function parseHours(string $text): ?int
    {
        $value = mb_strtolower(trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $text)));
        $value = trim((string) preg_replace('/\s*(hours|hour|hrs|hr|h)$/u', '', $value));
        if ($value === '' || $value === '-' || $value === '–' || $value === '—') {
            return 0;
        }
        if (preg_match('/^(-?)(\d+):([0-5]\d)$/', $value, $matches) === 1) {
            $minutes = ((int) $matches[2]) * 60 + (int) $matches[3];

            return ($matches[1] === '-' ? -$minutes : $minutes) * 60;
        }
        $value = str_replace([' ', "'"], '', $value);
        $lastDot = strrpos($value, '.');
        $lastComma = strrpos($value, ',');
        if ($lastDot !== false && $lastComma !== false) {
            // The separator that comes last is the decimal separator, the other one groups thousands
            $value = $lastComma > $lastDot
                ? str_replace(',', '.', str_replace('.', '', $value))
                : str_replace(',', '', $value);
        } elseif ($lastComma !== false) {
            $value = str_replace(',', '.', $value);
        }
        if (preg_match('/^-?(\d+(\.\d*)?|\.\d+)$/', $value) !== 1) {
            return null;
        }

        return ((int) round(((float) $value) * 60)) * 60;
    }

    /**
     * Parses a week column header to the key of its week (the monday, Y-m-d). Returns an error message instead if the
     * header looks like a week but can not be used, and null if it is not a week at all.
     *
     * @param  string|null  $previousWeek  Week of the previous dated column, to give dates without a year the right year
     * @return array{week: string}|array{error: string}|null
     */
    public function parseWeekHeader(string $header, string $dateFormat = self::DATE_FORMAT_MDY, ?CarbonInterface $firstWeek = null, ?string $previousWeek = null): ?array
    {
        $text = mb_strtolower(trim(str_replace("\u{00A0}", ' ', $header)));
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        // "w/c 4 Jan", "Week of Jan 4", "Week commencing 4/1/2027", "Mon 4 Jan"
        $text = (string) preg_replace('/^(w\/c|w\/b|w\/e|wc|wb|week (of|commencing|beginning|starting|ending)|wk of|starting|beginning)\b[\s:.,]*/u', '', $text);
        $text = (string) preg_replace('/^(mon|monday|tue|tues|tuesday|wed|wednesday|thu|thur|thurs|thursday|fri|friday|sat|saturday|sun|sunday)\b[\s,.]*/u', '', $text);
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        // Relative weeks: W1, Wk 2, Week 3
        if (preg_match('/^(?:w|wk|week)\s*\.?\s*#?(\d{1,3})$/u', $text, $matches) === 1) {
            $number = (int) $matches[1];
            if ($number < 1) {
                return ['error' => 'Week numbers start at W1.'];
            }
            if ($firstWeek === null) {
                return ['error' => 'Columns like W1, W2 need the first week: pick the week of W1.'];
            }

            return ['week' => $this->weekService->mondayOf($firstWeek)->addWeeks($number - 1)->format(WeekService::DATE_FORMAT)];
        }

        $year = null;
        $month = null;
        $day = null;
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $text, $matches) === 1) {
            // ISO: 2027-01-04
            [$year, $month, $day] = [(int) $matches[1], (int) $matches[2], (int) $matches[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})(?:[-\/.](\d{2}|\d{4}))?$/', $text, $matches) === 1) {
            // Numeric: 1/4/2027 (mdy) or 4/1/2027 (dmy), the year is optional
            [$first, $second] = [(int) $matches[1], (int) $matches[2]];
            [$month, $day] = $dateFormat === self::DATE_FORMAT_DMY ? [$second, $first] : [$first, $second];
            $year = isset($matches[3]) ? $this->fullYear($matches[3]) : null;
            if ($month > 12) {
                return ['error' => sprintf('"%s" is not a valid date as %s. Check the date format.', trim($header), $dateFormat === self::DATE_FORMAT_DMY ? 'day/month/year' : 'month/day/year')];
            }
        } elseif (preg_match('/^([a-z]{3,9})\.?\s?-?\s?(\d{1,2})(?:st|nd|rd|th)?(?:,?[\s\-\/]+(\d{4}|\d{2}))?$/u', $text, $matches) === 1) {
            // Jan 4, Jan 4 2027, January 4, 2027, Jan-4-27
            $month = $this->monthNumber($matches[1]);
            $day = (int) $matches[2];
            $year = isset($matches[3]) ? $this->fullYear($matches[3]) : null;
        } elseif (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s\-\/]?([a-z]{3,9})\.?(?:,?[\s\-\/]+(\d{4}|\d{2}))?$/u', $text, $matches) === 1) {
            // 4 Jan, 4 Jan 2027, 4-Jan-27
            $day = (int) $matches[1];
            $month = $this->monthNumber($matches[2]);
            $year = isset($matches[3]) ? $this->fullYear($matches[3]) : null;
        } else {
            return null;
        }
        if ($month === null) {
            return null;
        }
        $year ??= $this->guessYear($month, $day, $firstWeek, $previousWeek);
        if (! checkdate($month, $day, $year)) {
            return ['error' => sprintf('"%s" is not a valid date.', trim($header))];
        }

        return ['week' => $this->weekService->weekKey($this->dateOf($year, $month, $day))];
    }

    /**
     * @param  list<array{member: Member|null, role_label: string|null, is_tentative: bool, note: string|null, weeks: array<string, int>}>  $targets
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function applyLines(Project $project, array $targets, string $mode): array
    {
        return DB::transaction(function () use ($project, $targets, $mode): array {
            // Serialises imports and copies into the same project
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $project->starts_on = $locked->starts_on;
            $project->ends_on = $locked->ends_on;

            $existing = ProjectAllocation::query()
                ->whereBelongsTo($project, 'project')
                ->with('weeks')
                ->orderBy('sort_order')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
            /** @var array<string, ProjectAllocation> $memberLines */
            $memberLines = [];
            /** @var array<string, list<ProjectAllocation>> $roleLines */
            $roleLines = [];
            foreach ($existing as $line) {
                if ($line->member_id !== null) {
                    $memberLines[$line->member_id] = $line;
                } elseif ($line->role_label !== null) {
                    $roleLines[$this->normalize($line->role_label)][] = $line;
                }
            }

            // Rows for the same person become one line
            $merged = [];
            foreach ($targets as $target) {
                $key = $target['member'] !== null ? 'member:'.$target['member']->getKey() : 'role:'.count($merged);
                if (isset($merged[$key])) {
                    foreach ($target['weeks'] as $weekKey => $seconds) {
                        $merged[$key]['weeks'][$weekKey] = ($merged[$key]['weeks'][$weekKey] ?? 0) + $seconds;
                    }
                    $merged[$key]['note'] ??= $target['note'];

                    continue;
                }
                $merged[$key] = $target;
            }

            $cells = [];
            $touched = [];
            $allWeeks = [];
            $roleUsage = [];
            foreach ($merged as $target) {
                $member = $target['member'];
                $allocation = null;
                if ($member !== null) {
                    $allocation = $memberLines[$member->getKey()] ?? null;
                } else {
                    $label = trim((string) $target['role_label']);
                    if ($label === '') {
                        throw ValidationException::withMessages(['rows' => ['Every row needs a member or a role.']]);
                    }
                    $labelKey = $this->normalize($label);
                    $used = $roleUsage[$labelKey] ?? 0;
                    $allocation = $roleLines[$labelKey][$used] ?? null;
                    $roleUsage[$labelKey] = $used + 1;
                }
                if ($allocation === null) {
                    $allocation = $this->allocationService->addLine(
                        $project,
                        $member,
                        $member === null ? trim((string) $target['role_label']) : null,
                        $target['is_tentative'],
                        $target['note'],
                    );
                    $allocation->setRelation('weeks', new Collection);
                }

                $current = [];
                foreach ($allocation->weeks as $week) {
                    $current[$week->week_start->format(WeekService::DATE_FORMAT)] = $week->seconds;
                }
                $new = $mode === self::MODE_REPLACE ? array_fill_keys(array_keys($current), 0) : $current;
                foreach ($target['weeks'] as $weekKey => $seconds) {
                    if ($seconds <= 0) {
                        continue;
                    }
                    $new[$weekKey] = ($new[$weekKey] ?? 0) + $seconds;
                    $allWeeks[$weekKey] = true;
                }
                foreach ($new as $weekKey => $seconds) {
                    if ($seconds > self::MAX_SECONDS_PER_WEEK) {
                        throw ValidationException::withMessages(['rows' => [sprintf('The week of %s would have more hours than a week has.', $weekKey)]]);
                    }
                    if (($current[$weekKey] ?? 0) === $seconds) {
                        continue;
                    }
                    $cells[] = ['allocation_id' => $allocation->getKey(), 'week_start' => (string) $weekKey, 'seconds' => $seconds];
                }
                $touched[$allocation->getKey()] = true;
            }

            if (count($cells) > 0) {
                $this->allocationService->upsertCells($project, $cells);
            }

            if ($project->starts_on === null && $project->ends_on === null && count($allWeeks) > 0) {
                $weekKeys = array_keys($allWeeks);
                sort($weekKeys);
                $project->starts_on = Carbon::parse($weekKeys[0], 'UTC');
                $project->ends_on = Carbon::parse($weekKeys[count($weekKeys) - 1], 'UTC')->addDays(6);
                $project->save();
            }

            return array_map('strval', array_keys($touched));
        });
    }

    /**
     * Finds the header row: the first row (of the first rows) with a name or role column and at least one cell that
     * looks like a week. Without such a row, the first row with a name or role column (its missing weeks are reported).
     *
     * @param  list<list<string>>  $table
     * @return array{0: int, 1: int, 2: int|null}|null Index of the row, name column, role column (if there is a separate one)
     */
    private function findHeader(array $table, string $dateFormat, ?CarbonInterface $firstWeek): ?array
    {
        $fallback = null;
        $limit = min(count($table), self::HEADER_SEARCH_ROWS);
        for ($index = 0; $index < $limit; $index++) {
            $personColumn = null;
            $roleColumn = null;
            $hasWeek = false;
            foreach ($table[$index] as $column => $cell) {
                $kind = $this->nameHeaderKind($cell);
                if ($kind === 'person' && $personColumn === null) {
                    $personColumn = $column;
                } elseif ($kind === 'role' && $roleColumn === null) {
                    $roleColumn = $column;
                } elseif ($kind === null && $this->parseWeekHeader($cell, $dateFormat, $firstWeek) !== null) {
                    $hasWeek = true;
                }
            }
            $header = match (true) {
                $personColumn !== null => [$index, $personColumn, $roleColumn],
                $roleColumn !== null => [$index, $roleColumn, null],
                default => null,
            };
            if ($header === null) {
                continue;
            }
            if ($hasWeek) {
                return $header;
            }
            $fallback ??= $header;
        }

        return $fallback;
    }

    /**
     * Whether a header cell names the person column ("Person", "Name", "Who", "Person / Role") or the role column.
     *
     * @return 'person'|'role'|null
     */
    private function nameHeaderKind(string $cell): ?string
    {
        $words = $this->words($cell);
        if (count($words) === 0 || count($words) > 3) {
            return null;
        }
        if (count(array_intersect($words, self::PERSON_HEADER_WORDS)) > 0) {
            return 'person';
        }
        if (count(array_intersect($words, self::ROLE_HEADER_WORDS)) > 0) {
            return 'role';
        }

        return null;
    }

    /**
     * Week of every week column of the header row. Columns that are neither weeks nor ignored columns are reported.
     *
     * @param  list<string>  $headerCells
     * @param  list<int|null>  $skipColumns
     * @param  list<ImportError>  $errors
     * @return array<int, string> Week key by column index
     */
    private function weekColumns(array $headerCells, array $skipColumns, string $dateFormat, ?CarbonInterface $firstWeek, int $headerRow, array &$errors): array
    {
        $columns = [];
        $previousWeek = null;
        $columnOfWeek = [];
        foreach ($headerCells as $column => $cell) {
            if (in_array($column, $skipColumns, true) || $this->cleanText($cell) === '') {
                continue;
            }
            $parsed = $this->parseWeekHeader($cell, $dateFormat, $firstWeek, $previousWeek);
            if ($parsed === null) {
                if (! $this->isIgnoredHeader($cell)) {
                    $errors[] = ['row' => $headerRow, 'message' => sprintf('Column %s ("%s") is not a week, it was ignored.', $this->columnName($column), $this->cleanText($cell))];
                }

                continue;
            }
            if (isset($parsed['error'])) {
                $errors[] = ['row' => $headerRow, 'message' => sprintf('Column %s: %s The column was ignored.', $this->columnName($column), $parsed['error'])];

                continue;
            }
            $week = $parsed['week'];
            if (isset($columnOfWeek[$week])) {
                $errors[] = ['row' => $headerRow, 'message' => sprintf('Columns %s and %s are in the same week (%s), their hours are added up.', $this->columnName($columnOfWeek[$week]), $this->columnName($column), $week)];
            } else {
                $columnOfWeek[$week] = $column;
            }
            $columns[$column] = $week;
            $previousWeek = $week;
        }

        return $columns;
    }

    /**
     * A function that matches a name to the members of the organization: by name, then by job title, then by
     * first name. All case-insensitive.
     *
     * @return \Closure(string): ImportMatch
     */
    private function memberMatcher(Organization $organization): \Closure
    {
        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user')
            ->get();
        $byName = [];
        $byTitle = [];
        $byFirstName = [];
        foreach ($members as $member) {
            $name = $this->normalize($member->user->name);
            $byName[$name][] = $member;
            if ($member->job_title !== null && trim($member->job_title) !== '') {
                $byTitle[$this->normalize($member->job_title)][] = $member;
            }
            $firstName = explode(' ', $name)[0];
            if ($firstName !== '') {
                $byFirstName[$firstName][] = $member;
            }
        }

        return function (string $name) use ($byName, $byTitle, $byFirstName): array {
            $key = $this->normalize($name);
            $indexes = ['name' => $byName, 'job_title' => $byTitle];
            if (! str_contains($key, ' ')) {
                $indexes['first_name'] = $byFirstName;
            }
            foreach ($indexes as $matchedBy => $index) {
                $found = $index[$key] ?? [];
                if (count($found) === 1) {
                    return [
                        'status' => 'matched',
                        'member_id' => $found[0]->getKey(),
                        'member_name' => $found[0]->user->name,
                        'matched_by' => $matchedBy,
                        'candidates' => [],
                    ];
                }
                if (count($found) > 1) {
                    return [
                        'status' => 'ambiguous',
                        'member_id' => null,
                        'member_name' => null,
                        'matched_by' => $matchedBy,
                        'candidates' => array_map(fn (Member $member): array => [
                            'member_id' => $member->getKey(),
                            'member_name' => $member->user->name,
                            'job_title' => $member->job_title,
                        ], $found),
                    ];
                }
            }

            return $this->unmatched();
        };
    }

    /**
     * @return ImportMatch
     */
    private function unmatched(): array
    {
        return ['status' => 'unmatched', 'member_id' => null, 'member_name' => null, 'matched_by' => null, 'candidates' => []];
    }

    /**
     * Rows of a CSV file. The delimiter (comma, semicolon or tab) is detected from the header row.
     * Files that are not UTF-8 are read as Windows-1252.
     *
     * @return list<list<string>>
     */
    private function csvTable(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        if (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = (string) mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        $delimiter = $this->detectDelimiter($csv);

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream');
        }
        fwrite($handle, $csv);
        rewind($handle);
        $table = [];
        while (($record = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $table[] = array_map(fn (?string $cell): string => $cell ?? '', $record);
        }
        fclose($handle);

        return $table;
    }

    private function detectDelimiter(string $csv): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $csv) ?: [];
        $sample = null;
        foreach (array_slice($lines, 0, self::HEADER_SEARCH_ROWS) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $sample ??= $line;
            if (preg_match('/\b(person|name|role|who)\b/i', $line) === 1) {
                $sample = $line;

                break;
            }
        }
        if ($sample === null) {
            return ',';
        }
        // Quoted parts can hold any delimiter
        $sample = (string) preg_replace('/"[^"]*"/', '', $sample);
        $counts = [',' => substr_count($sample, ','), ';' => substr_count($sample, ';'), "\t" => substr_count($sample, "\t")];
        arsort($counts);
        $delimiter = (string) array_key_first($counts);

        return $counts[$delimiter] > 0 ? $delimiter : ',';
    }

    /**
     * Cells of the first worksheet (or the hours calculator tab of an estimate workbook) as text. Date cells become Y-m-d, formulas are calculated.
     *
     * @return list<list<string>>
     */
    private function spreadsheetTable(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $spreadsheet = $reader->load($path);
        // A whole estimate workbook: read its hours calculator tab
        $sheet = $spreadsheet->getSheet(0);
        foreach ($spreadsheet->getWorksheetIterator() as $worksheet) {
            $title = mb_strtolower($worksheet->getTitle());
            if (str_contains($title, 'hours calculator') || str_contains($title, 'people time')) {
                $sheet = $worksheet;

                break;
            }
        }
        $table = [];
        foreach ($sheet->getRowIterator() as $row) {
            $cells = [];
            $iterator = $row->getCellIterator();
            $iterator->setIterateOnlyExistingCells(false);
            foreach ($iterator as $cell) {
                $cells[] = $this->spreadsheetCellText($cell);
            }
            $index = $row->getRowIndex() - 1;
            while (count($table) < $index) {
                $table[] = [];
            }
            $table[$index] = $cells;
        }
        $spreadsheet->disconnectWorksheets();

        return array_values($table);
    }

    private function spreadsheetCellText(Cell $cell): string
    {
        // Prefer the value the spreadsheet app saved: formulas of exported workbooks can refer to other tabs
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : null;
        if ($value === null) {
            try {
                $value = $cell->getCalculatedValue();
            } catch (\Throwable) {
                $value = $cell->getOldCalculatedValue();
            }
        }
        if ($value === null) {
            return '';
        }
        if ((is_int($value) || is_float($value)) && SpreadsheetDate::isDateTime($cell)) {
            return Carbon::instance(SpreadsheetDate::excelToDateTimeObject($value))->format(WeekService::DATE_FORMAT);
        }
        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function guessYear(int $month, int $day, ?CarbonInterface $firstWeek, ?string $previousWeek): int
    {
        if ($previousWeek !== null) {
            // Columns go forward in time: a date before the previous column is in the next year (Dec → Jan)
            $previous = Carbon::parse($previousWeek, 'UTC');
            $year = $previous->year;
            if (checkdate($month, $day, $year) && $this->dateOf($year, $month, $day)->lt($previous->copy()->subDays(7))) {
                $year++;
            }

            return $year;
        }
        // The year that puts the date closest to the first week (or today)
        $base = $firstWeek !== null ? Carbon::instance($firstWeek) : Carbon::now('UTC');
        $best = $base->year;
        $bestDistance = null;
        foreach ([$base->year - 1, $base->year, $base->year + 1] as $year) {
            if (! checkdate($month, $day, $year)) {
                continue;
            }
            $distance = abs($this->dateOf($year, $month, $day)->diffInDays($base, false));
            if ($bestDistance === null || $distance < $bestDistance) {
                $best = $year;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    private function dateOf(int $year, int $month, int $day): Carbon
    {
        return Carbon::parse(sprintf('%04d-%02d-%02d', $year, $month, $day), 'UTC');
    }

    private function fullYear(string $year): int
    {
        return strlen($year) === 2 ? 2000 + (int) $year : (int) $year;
    }

    private function monthNumber(string $name): ?int
    {
        $prefix = substr($name, 0, 3);
        $month = self::MONTHS[$prefix] ?? null;
        if ($month === null) {
            return null;
        }
        // "jan", "janu", "january" are fine; "jane" is not a month
        $full = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'][$month - 1];
        if (! str_starts_with($full, $name) && $name !== 'sept') {
            return null;
        }

        return $month;
    }

    private function normalizedWeekKey(string $weekKey): string
    {
        return $this->weekService->weekKey(Carbon::parse($weekKey, 'UTC'));
    }

    private function isIgnoredHeader(string $cell): bool
    {
        if (preg_match('/[$€£%]/u', $cell) === 1) {
            return true;
        }

        return count(array_intersect($this->words($cell), self::IGNORED_HEADER_WORDS)) > 0;
    }

    private function isTotalLabel(string $label): bool
    {
        return preg_match('/^(grand\s+)?(sub)?totals?:?$|^sum:?$/i', trim($label)) === 1;
    }

    /**
     * @param  list<string>  $cells
     */
    private function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($this->cleanText($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : array_values(array_filter($words, fn (string $word): bool => ! in_array($word, ['and', 'or'], true)));
    }

    private function cleanText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));
    }

    private function normalize(string $text): string
    {
        return mb_strtolower($this->cleanText($text));
    }

    /**
     * Spreadsheet name of a column: 0 is A, 26 is AA.
     */
    private function columnName(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $name = chr(65 + $remainder).$name;
            $index = intdiv($index - 1, 26);
        }

        return $name;
    }
}
