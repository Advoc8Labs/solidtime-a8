<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\PlanImportController;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\User;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanImportService;
use App\Service\Resourcing\WeekService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(PlanImportController::class)]
#[UsesClass(PlanImportService::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(WeekService::class)]
class PlanImportEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    private const string CSV = "Person,2027-01-04,2027-01-11,Total\nAnna Berg,8,\"4,5\",12.5\nDesigner,2,2,4\n";

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function project(Organization $organization, ?string $startsOn = '2027-01-04', ?string $endsOn = '2027-01-31'): Project
    {
        return Project::factory()->forOrganization($organization)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'plan_status' => PlanStatus::Estimate,
        ]);
    }

    private function namedMember(Organization $organization, string $name): Member
    {
        return Member::factory()->forOrganization($organization)
            ->forUser(User::factory()->create(['name' => $name]))
            ->create();
    }

    // ----- preview -----

    public function test_preview_returns_rows_with_matches_and_saves_nothing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $anna = $this->namedMember($data->organization, 'Anna Berg');
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => self::CSV,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.header_row', 1);
        $response->assertJsonPath('data.weeks', ['2027-01-04', '2027-01-11']);
        $response->assertJsonPath('data.errors', []);
        $response->assertJsonPath('data.rows.0.row', 2);
        $response->assertJsonPath('data.rows.0.name', 'Anna Berg');
        $response->assertJsonPath('data.rows.0.match.status', 'matched');
        $response->assertJsonPath('data.rows.0.match.member_id', $anna->getKey());
        $response->assertJsonPath('data.rows.0.weeks', ['2027-01-04' => 8 * self::HOUR, '2027-01-11' => 16200]);
        $response->assertJsonPath('data.rows.0.total_seconds', 12 * self::HOUR + 1800);
        $response->assertJsonPath('data.rows.1.match.status', 'unmatched');
        $response->assertJsonPath('data.rows.1.role_label', 'Designer');
        $response->assertJsonPath('data.checks.0.code', 'totals_match');
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_preview_returns_the_checks_against_the_totals_of_the_sheet(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => "Person,2027-01-04,2027-01-11,Total\nAnna,8,8,20\n",
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.checks.0.level', 'error');
        $response->assertJsonPath('data.checks.0.code', 'total_mismatch');
        $response->assertJsonPath('data.checks.0.row', 2);
        $response->assertJsonPath('data.checks.0.message', 'Anna: the sheet\'s total is 20 h, but the weeks add up to 16 h. Check for a week cell that is not a number, or hours in a week without a date.');
    }

    public function test_preview_accepts_a_csv_file_and_the_date_format(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);
        $file = UploadedFile::fake()->createWithContent('People Time - Hours Calculator.csv', "Name,4/1/2027,11/1/2027\nBen,1,2\n");

        // Act
        $response = $this->post(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'file' => $file,
            'date_format' => 'dmy',
        ], ['Accept' => 'application/json']);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.weeks', ['2027-01-04', '2027-01-11']);
    }

    public function test_preview_uses_the_project_start_for_relative_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization, '2027-02-03', '2027-03-01');
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => "Role,W1,W2\nEditor,1,1\n",
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.weeks', ['2027-02-01', '2027-02-08']);
    }

    public function test_preview_rejects_files_over_five_megabytes(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);
        $file = UploadedFile::fake()->create('sheet.csv', 5121, 'text/csv');

        // Act
        $response = $this->post(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'file' => $file,
        ], ['Accept' => 'application/json']);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors(['file']);
    }

    public function test_preview_rejects_csv_text_over_five_megabytes(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => str_repeat('a', 5 * 1024 * 1024 + 1),
        ]);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors(['csv']);
    }

    public function test_preview_needs_a_file_or_csv_and_a_valid_date_format(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'date_format' => 'ymd',
            'first_week' => '04/01/2027',
        ]);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors(['csv', 'file', 'date_format', 'first_week']);
    }

    public function test_preview_rejects_other_file_types(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->post(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'file' => UploadedFile::fake()->create('sheet.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors(['file']);
    }

    public function test_preview_needs_the_plan_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all']);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => self::CSV,
        ]);

        // Assert
        $this->assertResponseCode($response, 403);
    }

    public function test_employee_can_not_preview(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $project->getKey()]), [
            'csv' => self::CSV,
        ]);

        // Assert
        $this->assertResponseCode($response, 403);
    }

    public function test_preview_of_a_project_of_another_organization_is_forbidden(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $other = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import.preview', [$data->organization->getKey(), $other->getKey()]), [
            'csv' => self::CSV,
        ]);

        // Assert
        $this->assertResponseCode($response, 403);
    }

    // ----- commit -----

    public function test_commit_adds_the_rows_and_returns_all_lines_and_the_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization, null, null);
        $anna = $this->namedMember($data->organization, 'Anna Berg');
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $project->getKey()]), [
            'rows' => [
                ['name' => 'Anna Berg', 'member_id' => $anna->getKey(), 'weeks' => ['2027-01-04' => 8 * self::HOUR, '2027-01-11' => 16200]],
                ['name' => 'Designer', 'role_label' => 'Designer', 'weeks' => ['2027-01-04' => 2 * self::HOUR]],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.member_id', $anna->getKey());
        $response->assertJsonPath('data.0.total_seconds', 12 * self::HOUR + 1800);
        $response->assertJsonPath('data.1.role_label', 'Designer');
        $response->assertJsonPath('project.starts_on', '2027-01-04');
        $response->assertJsonPath('project.ends_on', '2027-01-17');
    }

    public function test_commit_in_replace_mode_replaces_the_weeks_of_existing_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $anna = $this->namedMember($data->organization, 'Anna Berg');
        $line = ProjectAllocation::factory()->forProject($project)->forMember($anna)
            ->withWeeks(Carbon::parse('2027-01-04'), 2, 5 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $project->getKey()]), [
            'mode' => 'replace',
            'rows' => [
                ['member_id' => $anna->getKey(), 'weeks' => ['2027-01-18' => self::HOUR]],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(1, AllocationWeek::query()->where('allocation_id', $line->getKey())->count());
        $response->assertJsonPath('data.0.total_seconds', self::HOUR);
    }

    public function test_commit_validates_rows(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $stranger = Member::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $project->getKey()]), [
            'mode' => 'merge',
            'rows' => [
                ['member_id' => $stranger->getKey(), 'weeks' => ['2027-01-04' => self::HOUR]],
                ['weeks' => ['2027-01-04' => self::HOUR]],
                ['role_label' => 'Designer', 'weeks' => ['2027-01-05' => self::HOUR]],
                ['role_label' => 'Designer', 'weeks' => ['2027-01-04' => 604801]],
                ['role_label' => 'Designer'],
            ],
        ]);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors([
            'mode',
            'rows.0.member_id',
            'rows.1.member_id',
            'rows.2.weeks',
            'rows.3.weeks.2027-01-04',
            'rows.4.weeks',
        ]);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_commit_needs_rows(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $project->getKey()]), [
            'rows' => [],
        ]);

        // Assert
        $this->assertResponseCode($response, 422);
        $response->assertJsonValidationErrors(['rows']);
    }

    public function test_commit_needs_the_plan_permission(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $project->getKey()]), [
            'rows' => [['role_label' => 'Designer', 'weeks' => ['2027-01-04' => self::HOUR]]],
        ]);

        // Assert
        $this->assertResponseCode($response, 403);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_commit_into_a_project_of_another_organization_is_forbidden(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $other = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.import', [$data->organization->getKey(), $other->getKey()]), [
            'rows' => [['role_label' => 'Designer', 'weeks' => ['2027-01-04' => self::HOUR]]],
        ]);

        // Assert
        $this->assertResponseCode($response, 403);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    // ----- copy from -----

    public function test_copy_from_copies_the_plan_of_another_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $source = $this->project($data->organization, '2026-03-02', '2026-03-29');
        $target = $this->project($data->organization, '2027-01-04', '2027-01-31');
        $anna = $this->namedMember($data->organization, 'Anna Berg');
        ProjectAllocation::factory()->forProject($source)->forMember($anna)
            ->withWeeks(Carbon::parse('2026-03-02'), 2, 10 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($source)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-03-09'), 1, 4 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $source->getKey()]), [
            'include_roles' => false,
            'scale_percent' => 50,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.member_id', $anna->getKey());
        $response->assertJsonPath('data.0.total_seconds', 10 * self::HOUR);
        $this->assertSame(['2027-01-04', '2027-01-11'], AllocationWeek::query()->orderBy('week_start')
            ->whereIn('allocation_id', ProjectAllocation::query()->where('project_id', $target->getKey())->select('id'))
            ->get()->map(fn (AllocationWeek $week): string => $week->week_start->toDateString())->all());
    }

    public function test_copy_from_a_project_of_another_organization_is_forbidden(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $target = $this->project($data->organization);
        $source = $this->project(Organization::factory()->create(), '2026-03-02', '2026-03-29');
        ProjectAllocation::factory()->forProject($source)->roleOnly()
            ->withWeeks(Carbon::parse('2026-03-02'), 1, self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $source->getKey()]));

        // Assert
        $this->assertResponseCode($response, 403);
        $this->assertSame(0, ProjectAllocation::query()->where('project_id', $target->getKey())->count());
    }

    public function test_copy_from_a_project_the_user_can_not_see_is_forbidden(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:plan', 'resourcing:view:all', 'projects:view']);
        $target = $this->project($data->organization);
        $source = Project::factory()->forOrganization($data->organization)->create(['is_public' => false]);
        ProjectAllocation::factory()->forProject($source)->roleOnly()
            ->withWeeks(Carbon::parse('2026-03-02'), 1, self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $source->getKey()]));

        // Assert
        $this->assertResponseCode($response, 403);
    }

    public function test_copy_from_needs_the_plan_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'projects:view:all']);
        $target = $this->project($data->organization);
        $source = $this->project($data->organization, '2026-03-02', '2026-03-29');
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $source->getKey()]));

        // Assert
        $this->assertResponseCode($response, 403);
    }

    public function test_copy_from_validates_its_options_and_the_source(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $target = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $invalid = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $target->getKey()]), [
            'scale_percent' => 0,
            'first_week' => 'soon',
            'mode' => 'merge',
        ]);
        $same = $this->postJson(route('api.v1.resourcing.plan.copy-from', [$data->organization->getKey(), $target->getKey(), $target->getKey()]));

        // Assert
        $this->assertResponseCode($invalid, 422);
        $invalid->assertJsonValidationErrors(['scale_percent', 'first_week', 'mode']);
        $this->assertResponseCode($same, 422);
        $same->assertJsonValidationErrors(['source']);
    }
}
