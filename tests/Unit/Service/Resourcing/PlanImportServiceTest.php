<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Enums\PlanStatus;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\User;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanImportService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(PlanImportService::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(WeekService::class)]
class PlanImportServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private PlanImportService $service;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        $this->service = app(PlanImportService::class);
        $this->organization = Organization::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $name, ?string $jobTitle = null): Member
    {
        return Member::factory()
            ->forOrganization($this->organization)
            ->forUser(User::factory()->create(['name' => $name]))
            ->create(['job_title' => $jobTitle]);
    }

    private function project(?string $startsOn = '2027-01-04', ?string $endsOn = '2027-01-31'): Project
    {
        return Project::factory()->forOrganization($this->organization)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'plan_status' => PlanStatus::Estimate,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function weeksOf(ProjectAllocation $allocation): array
    {
        $weeks = [];
        foreach (AllocationWeek::query()->where('allocation_id', $allocation->getKey())->orderBy('week_start')->get() as $week) {
            $weeks[$week->week_start->toDateString()] = $week->seconds;
        }

        return $weeks;
    }

    // ----- parse: week headers -----

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function dateHeaderProvider(): array
    {
        return [
            'iso' => ['Person,2027-01-04,2027-01-11', 'mdy', ['2027-01-04', '2027-01-11']],
            'month/day/year' => ['Person,1/4/2027,1/11/2027', 'mdy', ['2027-01-04', '2027-01-11']],
            'day/month/year' => ['Person,4/1/2027,11/1/2027', 'dmy', ['2027-01-04', '2027-01-11']],
            'two digit year' => ['Person,04.01.27,11.01.27', 'dmy', ['2027-01-04', '2027-01-11']],
            'month name without year' => ['Person,Jan 4,Jan 11', 'mdy', ['2027-01-04', '2027-01-11']],
            'month name with year' => ['Person,Jan 4 2027,"January 11, 2027"', 'mdy', ['2027-01-04', '2027-01-11']],
            'day before month name' => ['Person,4 Jan 2027,11-Jan-27', 'mdy', ['2027-01-04', '2027-01-11']],
            'week commencing prefix' => ['Name,w/c 4 Jan,Week of Jan 11', 'mdy', ['2027-01-04', '2027-01-11']],
            'not a monday' => ['Who,2027-01-06,2027-01-15', 'mdy', ['2027-01-04', '2027-01-11']],
        ];
    }

    /**
     * @param  list<string>  $expectedWeeks
     */
    #[DataProvider('dateHeaderProvider')]
    public function test_parse_reads_week_headers_in_common_date_formats(string $header, string $dateFormat, array $expectedWeeks): void
    {
        // Arrange
        $csv = $header."\nAnna,8,4\n";

        // Act
        $preview = $this->service->parse($this->organization, $csv, $dateFormat);

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(1, $preview['header_row']);
        $this->assertSame($expectedWeeks, $preview['weeks']);
        $this->assertCount(1, $preview['rows']);
        $this->assertSame([$expectedWeeks[0] => 8 * self::HOUR, $expectedWeeks[1] => 4 * self::HOUR], $preview['rows'][0]['weeks']);
    }

    public function test_parse_gives_dates_without_a_year_the_next_year_after_december(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,Dec 21,Dec 28,Jan 4\nAnna,1,2,3\n");

        // Assert
        $this->assertSame(['2026-12-21', '2026-12-28', '2027-01-04'], $preview['weeks']);
    }

    public function test_parse_reads_relative_week_headers_from_the_first_week(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Role,W1,W2,Week 3,Total\nDesigner,10,10,5,25\n", 'mdy', Carbon::parse('2027-01-06'));

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(['2027-01-04', '2027-01-11', '2027-01-18'], $preview['weeks']);
        $this->assertSame(25 * self::HOUR, $preview['rows'][0]['total_seconds']);
    }

    public function test_parse_reports_relative_week_headers_without_a_first_week(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,W1,W2\nAnna,1,2\n");

        // Assert
        $this->assertSame([], $preview['rows']);
        $this->assertSame([], $preview['weeks']);
        $this->assertNotEmpty($preview['errors']);
        $this->assertStringContainsString('first week', $preview['errors'][0]['message']);
    }

    public function test_parse_ignores_total_and_rate_columns_and_reports_other_unknown_headers(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,Department,2027-01-04,2027-01-11,Total,Rate,$\nAnna,Video,8,4,12,150,1800\n");

        // Assert
        $this->assertSame(['2027-01-04', '2027-01-11'], $preview['weeks']);
        $this->assertSame(12 * self::HOUR, $preview['rows'][0]['total_seconds']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(1, $preview['errors'][0]['row']);
        $this->assertStringContainsString('Column B ("Department")', $preview['errors'][0]['message']);
    }

    public function test_parse_reports_a_date_that_does_not_fit_the_date_format(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,1/13/2027,1/20/2027\nAnna,1,2\n", 'dmy');

        // Assert
        $this->assertSame([], $preview['rows']);
        $this->assertStringContainsString('day/month/year', $preview['errors'][0]['message']);
    }

    public function test_parse_reports_a_sheet_without_a_header_row(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Anna,8,4\nBen,2,2\n");

        // Assert
        $this->assertNull($preview['header_row']);
        $this->assertSame([], $preview['rows']);
        $this->assertCount(1, $preview['errors']);
        $this->assertStringContainsString('No header row', $preview['errors'][0]['message']);
    }

    public function test_parse_reports_a_header_row_without_week_columns(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,Hours\nAnna,8\n");

        // Assert
        $this->assertSame(1, $preview['header_row']);
        $this->assertSame([], $preview['rows']);
        $this->assertStringContainsString('no week columns', $preview['errors'][count($preview['errors']) - 1]['message']);
    }

    public function test_parse_finds_the_header_below_a_title_and_skips_total_and_empty_rows(): void
    {
        // Arrange
        $csv = "People Time - Hours Calculator,,\nProject name: Launch,,\n,,\nPerson,2027-01-04,2027-01-11\nAnna,8,\n,,\nBen,,\nTotal,8,0\n";

        // Act
        $preview = $this->service->parse($this->organization, $csv);

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(4, $preview['header_row']);
        $this->assertCount(1, $preview['rows']);
        $this->assertSame(5, $preview['rows'][0]['row']);
        $this->assertSame('Anna', $preview['rows'][0]['name']);
        $this->assertSame(['2027-01-04' => 8 * self::HOUR], $preview['rows'][0]['weeks']);
    }

    // ----- parse: hours -----

    public function test_parse_reads_decimal_hours_with_a_comma_or_a_dot_and_keeps_the_exact_total(): void
    {
        // Arrange: semicolon-separated, as exported with a comma as the decimal separator
        $csv = "Person;2027-01-04;2027-01-11;2027-01-18;2027-01-25\nAnna;7,5;2.25;0,1;1:30\n";

        // Act
        $preview = $this->service->parse($this->organization, $csv);

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame([
            '2027-01-04' => 27000,
            '2027-01-11' => 8100,
            '2027-01-18' => 360,
            '2027-01-25' => 5400,
        ], $preview['rows'][0]['weeks']);
        $this->assertSame(27000 + 8100 + 360 + 5400, $preview['rows'][0]['total_seconds']);
    }

    public function test_parse_rounds_hours_to_whole_minutes(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04,2027-01-11\nAnna,1.333,\"2,0083\"\n");

        // Assert
        $this->assertSame(['2027-01-04' => 80 * 60, '2027-01-11' => 120 * 60], $preview['rows'][0]['weeks']);
        $this->assertSame(200 * 60, $preview['rows'][0]['total_seconds']);
    }

    public function test_parse_skips_and_reports_cells_that_are_not_hours(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04,2027-01-11,2027-01-18\nAnna,TBC,-3,4\n");

        // Assert
        $this->assertSame(['2027-01-18' => 4 * self::HOUR], $preview['rows'][0]['weeks']);
        $this->assertCount(2, $preview['errors']);
        $this->assertSame(2, $preview['errors'][0]['row']);
        $this->assertStringContainsString('"TBC"', $preview['errors'][0]['message']);
    }

    public function test_parse_reports_a_row_with_hours_but_no_name(): void
    {
        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04\n,8\n");

        // Assert
        $this->assertSame([], $preview['rows']);
        $this->assertSame(2, $preview['errors'][0]['row']);
    }

    // ----- parse: matching -----

    public function test_parse_matches_names_case_insensitively_then_job_titles(): void
    {
        // Arrange
        $anna = $this->member('Anna Berg', 'Producer');
        $this->member('Ben Ode', 'Editor');
        $this->member('Cleo Lim', 'Editor');
        $dana = $this->member('Dana Fox');

        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04\nanna berg,1\nPRODUCER,1\nEditor,1\nNobody Known,1\nDana,1\n");

        // Assert
        $rows = $preview['rows'];
        $this->assertSame('matched', $rows[0]['match']['status']);
        $this->assertSame($anna->getKey(), $rows[0]['match']['member_id']);
        $this->assertSame('name', $rows[0]['match']['matched_by']);
        $this->assertSame('matched', $rows[1]['match']['status']);
        $this->assertSame('job_title', $rows[1]['match']['matched_by']);
        $this->assertSame($anna->getKey(), $rows[1]['match']['member_id']);
        $this->assertSame('ambiguous', $rows[2]['match']['status']);
        $this->assertNull($rows[2]['match']['member_id']);
        $this->assertCount(2, $rows[2]['match']['candidates']);
        $this->assertSame('unmatched', $rows[3]['match']['status']);
        $this->assertSame('Nobody Known', $rows[3]['role_label']);
        $this->assertSame('matched', $rows[4]['match']['status']);
        $this->assertSame('first_name', $rows[4]['match']['matched_by']);
        $this->assertSame($dana->getKey(), $rows[4]['match']['member_id']);
    }

    public function test_parse_flags_two_members_with_the_same_name_as_ambiguous(): void
    {
        // Arrange
        $this->member('Sam Lee');
        $this->member('sam lee');

        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04\nSam Lee,1\n");

        // Assert
        $this->assertSame('ambiguous', $preview['rows'][0]['match']['status']);
        $this->assertCount(2, $preview['rows'][0]['match']['candidates']);
    }

    public function test_parse_does_not_match_members_of_other_organizations(): void
    {
        // Arrange
        Member::factory()->forUser(User::factory()->create(['name' => 'Anna Berg']))->create();

        // Act
        $preview = $this->service->parse($this->organization, "Person,2027-01-04\nAnna Berg,1\n");

        // Assert
        $this->assertSame('unmatched', $preview['rows'][0]['match']['status']);
    }

    public function test_parse_uses_a_separate_role_column_for_rows_without_a_person(): void
    {
        // Arrange
        $anna = $this->member('Anna Berg');

        // Act
        $preview = $this->service->parse($this->organization, "Role,Person,2027-01-04\nProducer,Anna Berg,5\nDesigner,,10\n");

        // Assert
        $this->assertSame($anna->getKey(), $preview['rows'][0]['match']['member_id']);
        $this->assertSame('Designer', $preview['rows'][1]['name']);
        $this->assertSame('unmatched', $preview['rows'][1]['match']['status']);
        $this->assertSame('Designer', $preview['rows'][1]['role_label']);
    }

    public function test_parse_reads_the_first_sheet_of_an_xlsx_file(): void
    {
        // Arrange
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'Person');
        $sheet->setCellValue('B1', SpreadsheetDate::PHPToExcel(new \DateTime('2027-01-04', new \DateTimeZone('UTC'))));
        $sheet->getStyle('B1')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_YYYYMMDD);
        $sheet->setCellValue('C1', 'Jan 11');
        $sheet->setCellValue('A2', 'Anna');
        $sheet->setCellValue('B2', 7.5);
        $sheet->setCellValue('C2', '=B2*2');
        $path = tempnam(sys_get_temp_dir(), 'plan').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        // Act
        $preview = $this->service->parseSpreadsheet($this->organization, $path);
        unlink($path);

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(['2027-01-04' => 27000, '2027-01-11' => 54000], $preview['rows'][0]['weeks']);
    }

    // ----- parse: estimate calculator layout -----

    /**
     * A small sheet in the layout of the "People Time - Hours Calculator" tab: week blocks of "Weekly %", "Weekly HRS",
     * "Weekly $$$" and a spacer from column G, week dates above, sections with ROLE and TEAM MEMBER columns.
     *
     * @return list<list<string>>
     */
    private function calculatorTable(bool $withDates = true): array
    {
        $row = function (array $cells): array {
            $row = array_fill(0, 18, '');
            foreach ($cells as $column => $value) {
                $row[$column] = $value;
            }

            return $row;
        };
        $header = fn (string $section): array => $row([
            1 => $section, 2 => 'ROLE', 3 => 'TEAM MEMBER', 4 => 'RATE', 5 => 'TOTAL HOURS',
            6 => 'Weekly %', 7 => 'Weekly HRS', 8 => 'Weekly $$$',
            10 => 'Weekly %', 11 => 'Weekly HRS', 12 => 'Weekly $$$',
            14 => 'Weekly %', 15 => 'Weekly HRS', 16 => 'Weekly $$$',
        ]);

        return [
            $row([1 => 'Hours Estimate']),
            $row([3 => 'Project Week Start (Date):', 4 => '11/09/2026']),
            $row([6 => 'WEEK 1', 10 => 'WEEK 2', 14 => 'WEEK 3']),
            $withDates ? $row([6 => '11/9/2026', 10 => '11/16/2026', 14 => '11/23/2026']) : $row([]),
            $header('MANAGEMENT'),
            $row([2 => 'Producer', 3 => 'Casey (EP)', 4 => '$293', 5 => '40', 6 => '50%', 7 => '20.00', 8 => '$5,860', 11 => '10.00', 15 => '10.00']),
            $row([2 => 'Designer', 3 => 'Freelance', 7 => '8.00', 10 => '0%']),
            $row([2 => 'Coordinator', 11 => '5.5']),
            $row([2 => 'Head of Growth - CONCESSION', 3 => 'Petra: waived', 12 => '-$11,250']),
            $row([2 => 'SUBTOTAL - PRE + POST MGMT', 7 => '28.00']),
            $row([4 => 'DAY RATES', 7 => 'DAYS']),
            $row([2 => 'Producer', 3 => 'Casey (EP)', 4 => '$1,550', 15 => '2.50']),
            $row([2 => 'SUBTOTAL - ONSITE', 15 => '2.50']),
            $row([]),
            $header('CREATIVE'),
            $row([2 => 'Art Director', 3 => 'Alex Kim', 7 => '4']),
            $row([2 => 'Insert each line item total on the budget tab', 6 => 'Week 1 HRS', 7 => 'Week 1 $$$', 8 => '$1,200']),
            $row([6 => '34', 7 => '$9,155', 8 => '$9,200']),
            $row([]),
            $row([2 => 'ASSUMPTIONS']),
            $row([2 => 'FTE Weekly Hours', 4 => '45']),
        ];
    }

    public function test_parse_reads_the_estimate_calculator_layout(): void
    {
        // Arrange
        $casey = $this->member('Casey Jones', 'Senior Executive Producer');
        $alex = $this->member('Alex Kim');

        // Act
        $preview = $this->service->parseTable($this->organization, $this->calculatorTable());

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(5, $preview['header_row']);
        $this->assertSame(['2026-11-09', '2026-11-16', '2026-11-23'], $preview['weeks']);
        $this->assertSame([6, 7, 8, 12, 16], array_column($preview['rows'], 'row'));
        [$hours, $freelance, $role, $onsite, $art] = $preview['rows'];

        $this->assertSame('Casey (EP)', $hours['name']);
        $this->assertSame('Producer', $hours['role']);
        $this->assertSame($casey->getKey(), $hours['match']['member_id']);
        $this->assertSame('first_name', $hours['match']['matched_by']);
        $this->assertSame(['2026-11-09' => 20 * self::HOUR, '2026-11-16' => 10 * self::HOUR, '2026-11-23' => 10 * self::HOUR], $hours['weeks']);

        $this->assertSame('unmatched', $freelance['match']['status']);
        $this->assertSame('Designer', $freelance['role_label']);
        $this->assertSame(['2026-11-09' => 8 * self::HOUR], $freelance['weeks']);

        $this->assertSame('Coordinator', $role['name']);
        $this->assertSame('unmatched', $role['match']['status']);
        $this->assertSame(['2026-11-16' => 5 * self::HOUR + 1800], $role['weeks']);

        // Onsite days × the FTE weekly hours ÷ 5 (45 h → 9 h a day)
        $this->assertSame('Casey (EP) (onsite days)', $onsite['name']);
        $this->assertSame($casey->getKey(), $onsite['match']['member_id']);
        $this->assertSame(['2026-11-23' => 22 * self::HOUR + 1800], $onsite['weeks']);

        // A new section is in hours again
        $this->assertSame($alex->getKey(), $art['match']['member_id']);
        $this->assertSame('name', $art['match']['matched_by']);
        $this->assertSame(['2026-11-09' => 4 * self::HOUR], $art['weeks']);
    }

    public function test_parse_counts_calculator_weeks_from_the_project_start_without_dates(): void
    {
        // Act
        $preview = $this->service->parseTable($this->organization, $this->calculatorTable(false));

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(['2026-11-09', '2026-11-16', '2026-11-23'], $preview['weeks']);
        $this->assertSame(['2026-11-09' => 20 * self::HOUR, '2026-11-16' => 10 * self::HOUR, '2026-11-23' => 10 * self::HOUR], $preview['rows'][0]['weeks']);
    }

    public function test_parse_reads_the_hours_calculator_tab_of_an_estimate_workbook(): void
    {
        // Arrange
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Estimated Budget');
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'Budget');
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('People Time - Hours Calculator');
        $sheet->fromArray($this->calculatorTable(), null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'plan').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        // Act
        $preview = $this->service->parseSpreadsheet($this->organization, $path);
        unlink($path);

        // Assert
        $this->assertSame([], $preview['errors']);
        $this->assertSame(['2026-11-09', '2026-11-16', '2026-11-23'], $preview['weeks']);
        $this->assertCount(5, $preview['rows']);
    }

    // ----- checks against the sheet's own totals -----

    /**
     * @param  array{level: string, code: string, row: int|null, message: string}[]  $checks
     * @return list<string>
     */
    private function checkCodes(array $checks): array
    {
        return array_map(fn (array $check): string => $check['level'].':'.$check['code'].':'.($check['row'] ?? '-'), $checks);
    }

    /**
     * The calculator sheet with the TOTAL HOURS column filled in like the real sheet: row totals in hours, onsite rows
     * and their subtotal in days.
     *
     * @return list<list<string>>
     */
    private function calculatorTableWithTotals(): array
    {
        $table = $this->calculatorTable();
        $table[5][5] = '40';
        $table[9][5] = '53.5';
        $table[11][5] = '2.5';
        $table[12][5] = '2.5';

        return $table;
    }

    public function test_parse_reports_that_the_calculator_matches_the_totals_of_the_sheet(): void
    {
        // Act
        $preview = $this->service->parseTable($this->organization, $this->calculatorTableWithTotals());

        // Assert
        $this->assertSame(['ok:totals_match:-', 'warning:no_team_member:8'], $this->checkCodes($preview['checks']));
        $this->assertSame('The hours of 2 rows and 2 subtotals match the sheet\'s own totals.', $preview['checks'][0]['message']);
        $this->assertSame('Coordinator has no team member, so it imports as a role line. Pick the person under "Goes to", or add the name in the sheet.', $preview['checks'][1]['message']);
    }

    public function test_parse_reports_rows_and_subtotals_that_do_not_match_the_totals_of_the_sheet(): void
    {
        // Arrange
        $table = $this->calculatorTableWithTotals();
        $table[5][5] = '42';
        $table[12][5] = '3';

        // Act
        $preview = $this->service->parseTable($this->organization, $table);

        // Assert
        $this->assertSame(['error:total_mismatch:6', 'error:subtotal_mismatch:13', 'warning:no_team_member:8'], $this->checkCodes($preview['checks']));
        $this->assertSame('Casey (EP): the sheet\'s total is 42 h, but the weeks add up to 40 h. Check for a week cell that is not a number, or hours in a week without a date.', $preview['checks'][0]['message']);
        $this->assertSame('"SUBTOTAL - ONSITE" is 3 days, but the rows above it add up to 2.5 days. A row may have been skipped, or the subtotal formula may leave a row out.', $preview['checks'][1]['message']);
        // The rows are still imported as read from the weeks
        $this->assertSame(40 * self::HOUR, $preview['rows'][0]['total_seconds']);
    }

    public function test_parse_reports_a_row_with_a_total_but_no_hours_in_its_weeks(): void
    {
        // Arrange
        $table = $this->calculatorTableWithTotals();
        $table[15][7] = '';
        $table[15][5] = '4';

        // Act
        $preview = $this->service->parseTable($this->organization, $table);

        // Assert
        $this->assertContains('warning:total_without_weeks:16', $this->checkCodes($preview['checks']));
        $this->assertNotContains(16, array_column($preview['rows'], 'row'));
    }

    public function test_parse_reports_a_person_with_different_roles_and_a_wrong_overall_total(): void
    {
        // Arrange
        $table = $this->calculatorTableWithTotals();
        $table[11][2] = 'Senior Producer';
        $overall = array_fill(0, 18, '');
        $overall[2] = 'Overall Totals';
        $overall[5] = '10 Hours';
        array_splice($table, 17, 0, [$overall]);

        // Act
        $preview = $this->service->parseTable($this->organization, $table);

        // Assert
        $codes = $this->checkCodes($preview['checks']);
        $this->assertContains('warning:overall_total_mismatch:18', $codes);
        $this->assertContains('warning:role_differs:6', $codes);
        $messages = array_column($preview['checks'], 'message', 'code');
        // 40 + 8 + 5.5 hours, 2.5 onsite days at 9 h, 4 hours
        $this->assertSame('The sheet\'s "Overall Totals" says 10 h, but the rows add up to 80 h (onsite days at 9 h a day). The import uses the rows, so the sheet\'s total formula may need fixing.', $messages['overall_total_mismatch']);
        $this->assertSame('Casey has different roles: Producer (row 6), Senior Producer (row 12). It only matters for rows that go to role lines; check the sheet.', $messages['role_differs']);
    }

    public function test_parse_checks_a_total_column_of_a_plain_sheet(): void
    {
        // Act
        $matching = $this->service->parse($this->organization, "Person,Total,2027-01-04,2027-01-11\nAnna,\"1,000\",500,500\nBen,8,8,\n");
        $wrong = $this->service->parse($this->organization, "Person,2027-01-04,2027-01-11,Total hours\nAnna,8,8,16\nBen,8,,10\n");
        $none = $this->service->parse($this->organization, "Person,2027-01-04\nAnna,8\n");

        // Assert
        $this->assertSame(['ok:totals_match:-'], $this->checkCodes($matching['checks']));
        $this->assertSame(['error:total_mismatch:3'], $this->checkCodes($wrong['checks']));
        $this->assertSame([], $none['checks']);
    }

    // ----- commit -----

    public function test_commit_adds_lines_for_people_and_roles_and_sets_an_empty_window(): void
    {
        // Arrange
        $project = $this->project(null, null);
        $anna = $this->member('Anna Berg');

        // Act
        $ids = $this->service->commit($project, [
            ['member_id' => $anna->getKey(), 'role_label' => null, 'weeks' => ['2027-01-04' => 8 * self::HOUR, '2027-01-11' => 4 * self::HOUR]],
            ['member_id' => null, 'role_label' => 'Designer', 'weeks' => ['2027-01-18' => 10 * self::HOUR]],
        ]);

        // Assert
        $this->assertCount(2, $ids);
        $annaLine = ProjectAllocation::query()->where('project_id', $project->getKey())->where('member_id', $anna->getKey())->firstOrFail();
        $this->assertSame(['2027-01-04' => 8 * self::HOUR, '2027-01-11' => 4 * self::HOUR], $this->weeksOf($annaLine));
        $roleLine = ProjectAllocation::query()->where('project_id', $project->getKey())->whereNull('member_id')->firstOrFail();
        $this->assertSame('Designer', $roleLine->role_label);
        $this->assertSame(['2027-01-18' => 10 * self::HOUR], $this->weeksOf($roleLine));
        $this->assertTrue(ProjectMember::query()->where('project_id', $project->getKey())->where('member_id', $anna->getKey())->exists());
        $project->refresh();
        $this->assertSame('2027-01-04', $project->starts_on?->toDateString());
        $this->assertSame('2027-01-24', $project->ends_on?->toDateString());
    }

    public function test_commit_keeps_an_existing_window(): void
    {
        // Arrange
        $project = $this->project('2027-01-04', '2027-01-10');

        // Act
        $this->service->commit($project, [
            ['member_id' => null, 'role_label' => 'Designer', 'weeks' => ['2027-03-01' => self::HOUR]],
        ]);

        // Assert
        $project->refresh();
        $this->assertSame('2027-01-04', $project->starts_on?->toDateString());
        $this->assertSame('2027-01-10', $project->ends_on?->toDateString());
    }

    public function test_commit_in_add_mode_sums_into_the_existing_line_of_the_person(): void
    {
        // Arrange
        $project = $this->project();
        $anna = $this->member('Anna Berg');
        $line = ProjectAllocation::factory()->forProject($project)->forMember($anna)
            ->withWeeks(Carbon::parse('2027-01-04'), 2, 5 * self::HOUR)->create();

        // Act: two rows for the same person are summed too
        $this->service->commit($project, [
            ['member_id' => $anna->getKey(), 'role_label' => null, 'weeks' => ['2027-01-11' => 3 * self::HOUR]],
            ['member_id' => $anna->getKey(), 'role_label' => null, 'weeks' => ['2027-01-11' => self::HOUR, '2027-01-18' => 2 * self::HOUR]],
        ], PlanImportService::MODE_ADD);

        // Assert
        $this->assertSame(1, ProjectAllocation::query()->where('project_id', $project->getKey())->count());
        $this->assertSame([
            '2027-01-04' => 5 * self::HOUR,
            '2027-01-11' => 9 * self::HOUR,
            '2027-01-18' => 2 * self::HOUR,
        ], $this->weeksOf($line));
    }

    public function test_commit_in_replace_mode_replaces_the_weeks_of_the_existing_line(): void
    {
        // Arrange
        $project = $this->project();
        $anna = $this->member('Anna Berg');
        $line = ProjectAllocation::factory()->forProject($project)->forMember($anna)
            ->withWeeks(Carbon::parse('2027-01-04'), 2, 5 * self::HOUR)->create();
        $other = ProjectAllocation::factory()->forProject($project)->roleOnly('Editor')
            ->withWeeks(Carbon::parse('2027-01-04'), 1, 2 * self::HOUR)->create();

        // Act
        $this->service->commit($project, [
            ['member_id' => $anna->getKey(), 'role_label' => null, 'weeks' => ['2027-01-11' => 3 * self::HOUR]],
        ], PlanImportService::MODE_REPLACE);

        // Assert
        $this->assertSame(['2027-01-11' => 3 * self::HOUR], $this->weeksOf($line));
        $this->assertSame(['2027-01-04' => 2 * self::HOUR], $this->weeksOf($other), 'Lines not in the import are not touched');
    }

    public function test_commit_merges_role_rows_into_role_lines_with_the_same_label_in_order(): void
    {
        // Arrange
        $project = $this->project();
        $existing = ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2027-01-04'), 1, 2 * self::HOUR)->create();

        // Act: two designers in the sheet, the plan has one designer line
        $this->service->commit($project, [
            ['member_id' => null, 'role_label' => 'designer', 'weeks' => ['2027-01-04' => self::HOUR]],
            ['member_id' => null, 'role_label' => 'Designer', 'weeks' => ['2027-01-04' => 4 * self::HOUR]],
        ]);

        // Assert
        $this->assertSame(['2027-01-04' => 3 * self::HOUR], $this->weeksOf($existing));
        $lines = ProjectAllocation::query()->where('project_id', $project->getKey())->whereNull('member_id')->orderBy('sort_order')->get();
        $this->assertCount(2, $lines);
        $this->assertSame(['2027-01-04' => 4 * self::HOUR], $this->weeksOf($lines[1]));
    }

    public function test_commit_rejects_more_than_a_week_of_hours_and_saves_nothing(): void
    {
        // Arrange
        $project = $this->project();
        $anna = $this->member('Anna Berg');
        ProjectAllocation::factory()->forProject($project)->forMember($anna)
            ->withWeeks(Carbon::parse('2027-01-04'), 1, 100 * self::HOUR)->create();

        // Act
        try {
            $this->service->commit($project, [
                ['member_id' => null, 'role_label' => 'Designer', 'weeks' => ['2027-01-04' => self::HOUR]],
                ['member_id' => $anna->getKey(), 'role_label' => null, 'weeks' => ['2027-01-04' => 100 * self::HOUR]],
            ]);
            $this->fail('Expected a validation exception');
        } catch (ValidationException) {
            // Expected
        }

        // Assert
        $this->assertSame(1, ProjectAllocation::query()->where('project_id', $project->getKey())->count());
    }

    public function test_commit_rejects_members_of_other_organizations(): void
    {
        // Arrange
        $project = $this->project();
        $stranger = Member::factory()->create();

        // Act & Assert
        $this->expectException(ValidationException::class);
        $this->service->commit($project, [
            ['member_id' => $stranger->getKey(), 'role_label' => null, 'weeks' => ['2027-01-04' => self::HOUR]],
        ]);
    }

    public function test_parse_then_commit_keeps_the_totals_of_the_sheet(): void
    {
        // Arrange
        $project = $this->project(null, null);
        $anna = $this->member('Anna Berg');
        $preview = $this->service->parse($this->organization, "Person,1/4/2027,1/11/2027,Total\nAnna Berg,\"7,5\",12.25,19.75\nDesigner,3,3,6\n");
        $lines = array_map(fn (array $row): array => [
            'member_id' => $row['match']['member_id'],
            'role_label' => $row['match']['member_id'] === null ? $row['role_label'] : null,
            'weeks' => $row['weeks'],
        ], $preview['rows']);

        // Act
        $this->service->commit($project, $lines);

        // Assert
        $annaLine = ProjectAllocation::query()->where('member_id', $anna->getKey())->firstOrFail();
        $this->assertSame((int) (19.75 * self::HOUR), array_sum($this->weeksOf($annaLine)));
        $roleLine = ProjectAllocation::query()->where('project_id', $project->getKey())->whereNull('member_id')->firstOrFail();
        $this->assertSame(6 * self::HOUR, array_sum($this->weeksOf($roleLine)));
    }

    // ----- copy from -----

    public function test_copy_from_moves_the_first_planned_week_to_the_start_of_the_target(): void
    {
        // Arrange
        $source = $this->project('2026-03-02', '2026-04-26');
        $target = $this->project('2027-02-01', '2027-03-28');
        $anna = $this->member('Anna Berg');
        ProjectAllocation::factory()->forProject($source)->forMember($anna)
            ->withWeeks(Carbon::parse('2026-03-09'), 2, 6 * self::HOUR)->create(['note' => 'Edit']);
        ProjectAllocation::factory()->forProject($source)->roleOnly('Designer')->tentative()
            ->withWeeks(Carbon::parse('2026-03-16'), 1, 3 * self::HOUR)->create();

        // Act
        $ids = $this->service->copyFrom($target, $source);

        // Assert
        $this->assertCount(2, $ids);
        $annaLine = ProjectAllocation::query()->where('project_id', $target->getKey())->where('member_id', $anna->getKey())->firstOrFail();
        $this->assertSame(['2027-02-01' => 6 * self::HOUR, '2027-02-08' => 6 * self::HOUR], $this->weeksOf($annaLine));
        $this->assertSame('Edit', $annaLine->note);
        $roleLine = ProjectAllocation::query()->where('project_id', $target->getKey())->whereNull('member_id')->firstOrFail();
        $this->assertSame(['2027-02-08' => 3 * self::HOUR], $this->weeksOf($roleLine));
        $this->assertTrue($roleLine->is_tentative);
        $this->assertSame(2, ProjectAllocation::query()->where('project_id', $source->getKey())->count(), 'The source is not changed');
    }

    public function test_copy_from_uses_the_given_first_week_scales_and_can_leave_out_roles(): void
    {
        // Arrange
        $source = $this->project('2026-03-02', '2026-04-26');
        $target = $this->project(null, null);
        $anna = $this->member('Anna Berg');
        ProjectAllocation::factory()->forProject($source)->forMember($anna)
            ->withWeeks(Carbon::parse('2026-03-02'), 2, 10 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($source)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-03-02'), 1, 3 * self::HOUR)->create();

        // Act
        $this->service->copyFrom($target, $source, Carbon::parse('2027-05-05'), false, 75);

        // Assert
        $lines = ProjectAllocation::query()->where('project_id', $target->getKey())->get();
        $this->assertCount(1, $lines);
        $this->assertSame(['2027-05-03' => 27000, '2027-05-10' => 27000], $this->weeksOf($lines[0]));
        $target->refresh();
        $this->assertSame('2027-05-03', $target->starts_on?->toDateString());
        $this->assertSame('2027-05-16', $target->ends_on?->toDateString());
    }

    public function test_copy_from_merges_into_existing_lines_of_the_same_person(): void
    {
        // Arrange
        $source = $this->project('2026-03-02', '2026-04-26');
        $target = $this->project('2027-01-04', '2027-01-31');
        $anna = $this->member('Anna Berg');
        ProjectAllocation::factory()->forProject($source)->forMember($anna)
            ->withWeeks(Carbon::parse('2026-03-02'), 1, 2 * self::HOUR)->create();
        $line = ProjectAllocation::factory()->forProject($target)->forMember($anna)
            ->withWeeks(Carbon::parse('2027-01-04'), 1, 5 * self::HOUR)->create();

        // Act
        $this->service->copyFrom($target, $source);

        // Assert
        $this->assertSame(1, ProjectAllocation::query()->where('project_id', $target->getKey())->count());
        $this->assertSame(['2027-01-04' => 7 * self::HOUR], $this->weeksOf($line));
    }

    public function test_copy_from_needs_a_first_week_and_planned_hours(): void
    {
        // Arrange
        $empty = $this->project();
        $source = $this->project('2026-03-02', '2026-04-26');
        ProjectAllocation::factory()->forProject($source)->roleOnly()
            ->withWeeks(Carbon::parse('2026-03-02'), 1, self::HOUR)->create();
        $target = $this->project(null, null);

        // Act & Assert
        try {
            $this->service->copyFrom($target, $empty);
            $this->fail('Expected a validation exception');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source', $exception->errors());
        }
        try {
            $this->service->copyFrom($target, $source);
            $this->fail('Expected a validation exception');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('first_week', $exception->errors());
        }
    }

    public function test_week_offset_counts_whole_weeks_in_both_directions(): void
    {
        // Act & Assert
        $this->assertSame(3, $this->service->weekOffset(Carbon::parse('2027-01-06'), Carbon::parse('2027-01-25')));
        $this->assertSame(-52, $this->service->weekOffset(Carbon::parse('2027-01-04'), Carbon::parse('2026-01-05')));
        $this->assertSame(0, $this->service->weekOffset(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-10')));
    }
}
