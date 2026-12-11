<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\EmploymentType;
use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\TeamController;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\TeamService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(TeamController::class)]
#[UsesClass(TeamService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(WeekService::class)]
class TeamEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        // A wednesday, the current week starts on 2026-12-14
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(Organization $organization, string $name, array $attributes = [], bool $placeholder = false): Member
    {
        $user = User::factory()->placeholder($placeholder)->create(['name' => $name]);

        return Member::factory()->forOrganization($organization)->forUser($user)
            ->role($placeholder ? Role::Placeholder : Role::Employee)
            ->create($attributes);
    }

    private function project(Organization $organization, PlanStatus $status = PlanStatus::Approved): Project
    {
        return Project::factory()->forOrganization($organization)->create(['plan_status' => $status]);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function team(Organization $organization, array $query = []): TestResponse
    {
        return $this->getJson(route('api.v1.resourcing.team.index', [$organization->getKey(), ...$query]));
    }

    /**
     * @return array<int, string>
     */
    private function names(TestResponse $response): array
    {
        return array_map(fn (array $person): string => $person['name'], $response->json('data'));
    }

    /**
     * @return array<string, array<string, mixed>> Keyed by name
     */
    private function byName(TestResponse $response): array
    {
        $result = [];
        foreach ($response->json('data') as $person) {
            $result[$person['name']] = $person;
        }

        return $result;
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function viewAllRoles(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
            'manager' => [Role::Manager],
        ];
    }

    public function test_index_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization);

        // Assert
        $response->assertForbidden();
    }

    public function test_index_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:own', 'resourcing:plan']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization);

        // Assert
        $response->assertForbidden();
    }

    #[DataProvider('viewAllRoles')]
    public function test_index_returns_everyone_for_the_current_week_and_the_next_nine_weeks_by_default(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $this->person($data->organization, 'Alice', ['job_title' => 'Designer', 'department' => 'Studio', 'employment_type' => EmploymentType::Freelance]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(10, 'weeks');
        $response->assertJsonPath('weeks.0', '2026-12-14');
        $response->assertJsonPath('weeks.9', '2027-02-15');
        $response->assertJsonCount($role === Role::Owner ? 2 : 3, 'data');
        $alice = $this->byName($response)['Alice'];
        $this->assertSame('Designer', $alice['job_title']);
        $this->assertSame('Studio', $alice['department']);
        $this->assertSame('freelance', $alice['employment_type']);
        $this->assertFalse($alice['is_placeholder']);
        $this->assertTrue($alice['matches']);
        $this->assertSame(400 * self::HOUR, $alice['free_total_seconds']);
        $this->assertCount(10, $alice['weeks']);
        $this->assertSame([
            'capacity_seconds' => 40 * self::HOUR,
            'firm_seconds' => 0,
            'tentative_seconds' => 0,
            'unplanned_actual_seconds' => 0,
            'leave_days' => 0,
            'holiday_days' => 0,
            'projects' => [],
        ], $alice['weeks']['2026-12-14']);
        $response->assertJsonPath('unassigned_roles', []);
        $this->assertArrayNotHasKey('cost_rate', $alice);
    }

    public function test_index_fails_for_a_member_of_another_organization_and_never_returns_people_of_other_organizations(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $other = $this->createUserWithRole(Role::Manager);
        $this->person($other->organization, 'Outsider');
        $otherProject = $this->project($other->organization);
        ProjectAllocation::factory()->forProject($otherProject)->roleOnly()
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $foreignResponse = $this->team($other->organization);
        $ownResponse = $this->team($data->organization);

        // Assert
        $foreignResponse->assertForbidden();
        $this->assertResponseCode($ownResponse, 200);
        $this->assertNotContains('Outsider', $this->names($ownResponse));
        $ownResponse->assertJsonCount(2, 'data');
        $ownResponse->assertJsonPath('unassigned_roles', []);
    }

    public function test_index_sorts_most_free_first(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $data->user->name = 'Owner';
        $data->user->save();
        $project = $this->project($data->organization);
        $busy = $this->person($data->organization, 'Busy');
        $half = $this->person($data->organization, 'Half');
        $over = $this->person($data->organization, 'Over');
        ProjectAllocation::factory()->forProject($project)->forMember($busy)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 30 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($half)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 20 * self::HOUR)->create();
        // Overbooked in the first week, free in the second: the overbooking does not take free time from other weeks
        ProjectAllocation::factory()->forProject($project)->forMember($over)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 50 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization, ['from' => '2026-12-14', 'to' => '2026-12-21']);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(['Owner', 'Half', 'Over', 'Busy'], $this->names($response));
        $people = $this->byName($response);
        $this->assertSame(80 * self::HOUR, $people['Owner']['free_total_seconds']);
        $this->assertSame(40 * self::HOUR, $people['Over']['free_total_seconds']);
        $this->assertSame(40 * self::HOUR, $people['Half']['free_total_seconds']);
        $this->assertSame(20 * self::HOUR, $people['Busy']['free_total_seconds']);
    }

    public function test_index_normalises_the_range_to_mondays(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization, ['from' => '2026-12-30', 'to' => '2027-01-12']);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('weeks', ['2026-12-28', '2027-01-04', '2027-01-11']);
    }

    public function test_index_validates_the_range_and_the_type(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $backwards = $this->team($data->organization, ['from' => '2027-01-12', 'to' => '2026-12-30']);
        $tooLong = $this->team($data->organization, ['from' => '2026-01-05', 'to' => '2027-06-30']);
        $badType = $this->team($data->organization, ['type' => 'contractor']);
        $badMinFree = $this->team($data->organization, ['min_free_seconds' => -1]);

        // Assert
        $backwards->assertUnprocessable();
        $backwards->assertJsonValidationErrors(['to']);
        $tooLong->assertUnprocessable();
        $tooLong->assertJsonValidationErrors(['to']);
        $badType->assertUnprocessable();
        $badType->assertJsonValidationErrors(['type']);
        $badMinFree->assertUnprocessable();
        $badMinFree->assertJsonValidationErrors(['min_free_seconds']);
    }

    public function test_index_counts_tentative_load_separately_from_firm_load(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $approved = $this->project($data->organization);
        $estimate = $this->project($data->organization, PlanStatus::Estimate);
        $tentativeOnApproved = $this->project($data->organization);
        $alice = $this->person($data->organization, 'Alice');
        ProjectAllocation::factory()->forProject($approved)->forMember($alice)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 20 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($estimate)->forMember($alice)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 5 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($tentativeOnApproved)->forMember($alice)->tentative()
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 3 * self::HOUR)->create();
        // Tracked time without a plan line is unplanned load (D11)
        TimeEntry::factory()->forMember($alice)
            ->startWithDuration(Carbon::parse('2026-12-14 09:00:00', 'UTC'), 2 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization, ['from' => '2026-12-14', 'to' => '2026-12-14', 'min_free_seconds' => 20 * self::HOUR]);

        // Assert
        $this->assertResponseCode($response, 200);
        $alice = $this->byName($response)['Alice'];
        $week = $alice['weeks']['2026-12-14'];
        $this->assertSame(20 * self::HOUR, $week['firm_seconds']);
        $this->assertSame(8 * self::HOUR, $week['tentative_seconds']);
        $this->assertSame(2 * self::HOUR, $week['unplanned_actual_seconds']);
        // Free time is capacity minus firm load only
        $this->assertSame(20 * self::HOUR, $alice['free_total_seconds']);
        $this->assertTrue($alice['matches']);
        $this->assertSame([
            ['project_id' => $approved->getKey(), 'project_name' => $approved->name, 'color' => $approved->color, 'seconds' => 20 * self::HOUR, 'is_tentative' => false],
            ['project_id' => $estimate->getKey(), 'project_name' => $estimate->name, 'color' => $estimate->color, 'seconds' => 5 * self::HOUR, 'is_tentative' => true],
            ['project_id' => $tentativeOnApproved->getKey(), 'project_name' => $tentativeOnApproved->name, 'color' => $tentativeOnApproved->color, 'seconds' => 3 * self::HOUR, 'is_tentative' => true],
        ], $week['projects']);
    }

    public function test_index_reduces_capacity_by_leave_and_holidays(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $fte = $this->person($data->organization, 'Fte', ['employment_type' => EmploymentType::Fte]);
        $freelancer = $this->person($data->organization, 'Freelancer', ['employment_type' => EmploymentType::Freelance]);
        MemberLeave::factory()->forMember($fte)
            ->between(Carbon::parse('2026-12-15'), Carbon::parse('2026-12-16'))
            ->create();
        OrganizationHoliday::factory()->forOrganization($data->organization)->on(Carbon::parse('2026-12-25'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization, ['from' => '2026-12-14', 'to' => '2026-12-21']);

        // Assert
        $this->assertResponseCode($response, 200);
        $people = $this->byName($response);
        $this->assertSame(24 * self::HOUR, $people['Fte']['weeks']['2026-12-14']['capacity_seconds']);
        $this->assertSame(2, $people['Fte']['weeks']['2026-12-14']['leave_days']);
        $this->assertSame(32 * self::HOUR, $people['Fte']['weeks']['2026-12-21']['capacity_seconds']);
        $this->assertSame(1, $people['Fte']['weeks']['2026-12-21']['holiday_days']);
        $this->assertSame(56 * self::HOUR, $people['Fte']['free_total_seconds']);
        // Holidays apply to FTE members only
        $this->assertSame(40 * self::HOUR, $people['Freelancer']['weeks']['2026-12-21']['capacity_seconds']);
        $this->assertSame(0, $people['Freelancer']['weeks']['2026-12-21']['holiday_days']);
    }

    public function test_index_excludes_placeholders_by_default(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->person($data->organization, 'Future Hire', [], true);
        Passport::actingAs($data->user);

        // Act
        $withoutPlaceholders = $this->team($data->organization);
        $withPlaceholders = $this->team($data->organization, ['include_placeholders' => 'true']);

        // Assert
        $this->assertResponseCode($withoutPlaceholders, 200);
        $this->assertNotContains('Future Hire', $this->names($withoutPlaceholders));
        $this->assertResponseCode($withPlaceholders, 200);
        $this->assertTrue($this->byName($withPlaceholders)['Future Hire']['is_placeholder']);
    }

    public function test_index_with_mine_returns_only_people_who_share_a_project_with_the_current_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $data->user->name = 'Me';
        $data->user->save();
        $planned = $this->project($data->organization);
        $memberOnly = $this->project($data->organization);
        $foreign = $this->project($data->organization);
        ProjectAllocation::factory()->forProject($planned)->forMember($data->member)->create();
        ProjectMember::factory()->forProject($memberOnly)->forMember($data->member)->create();
        $colleague = $this->person($data->organization, 'Colleague');
        $teammate = $this->person($data->organization, 'Teammate');
        $stranger = $this->person($data->organization, 'Stranger');
        ProjectAllocation::factory()->forProject($planned)->forMember($colleague)->create();
        ProjectAllocation::factory()->forProject($memberOnly)->forMember($teammate)->create();
        ProjectAllocation::factory()->forProject($foreign)->forMember($stranger)->create();
        $foreignRole = ProjectAllocation::factory()->forProject($foreign)->roleOnly('Editor')
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        $ownRole = ProjectAllocation::factory()->forProject($planned)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $mine = $this->team($data->organization, ['mine' => 'true']);
        $everyone = $this->team($data->organization, ['mine' => 'false']);

        // Assert
        $this->assertResponseCode($mine, 200);
        $names = $this->names($mine);
        sort($names);
        $this->assertSame(['Colleague', 'Me', 'Teammate'], $names);
        $mine->assertJsonCount(1, 'unassigned_roles');
        $mine->assertJsonPath('unassigned_roles.0.allocation_id', $ownRole->getKey());
        $this->assertResponseCode($everyone, 200);
        $everyone->assertJsonCount(5, 'data');
        $everyone->assertJsonCount(2, 'unassigned_roles');
        $this->assertContains($foreignRole->getKey(), array_column($everyone->json('unassigned_roles'), 'allocation_id'));
    }

    public function test_index_filters_by_type_and_department(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->person($data->organization, 'Studio Freelancer', ['employment_type' => EmploymentType::Freelance, 'department' => 'Studio']);
        $this->person($data->organization, 'Studio Crew', ['employment_type' => EmploymentType::Crew, 'department' => 'Studio']);
        $this->person($data->organization, 'Office Freelancer', ['employment_type' => EmploymentType::Freelance, 'department' => 'Office']);
        Passport::actingAs($data->user);

        // Act
        $byType = $this->team($data->organization, ['type' => 'freelance']);
        $byDepartment = $this->team($data->organization, ['department' => 'studio']);
        $byBoth = $this->team($data->organization, ['type' => 'freelance', 'department' => 'STUDIO']);

        // Assert
        $this->assertResponseCode($byType, 200);
        $names = $this->names($byType);
        sort($names);
        $this->assertSame(['Office Freelancer', 'Studio Freelancer'], $names);
        $names = $this->names($byDepartment);
        sort($names);
        $this->assertSame(['Studio Crew', 'Studio Freelancer'], $names);
        $this->assertSame(['Studio Freelancer'], $this->names($byBoth));
        // Filters remove people, they do not change "matches"
        $this->assertTrue($byBoth->json('data.0.matches'));
    }

    public function test_index_role_search_matches_job_title_and_role_labels_of_lines_without_removing_others(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $this->person($data->organization, 'Titled', ['job_title' => 'Senior Designer']);
        $assigned = $this->person($data->organization, 'Assigned', ['job_title' => 'Producer']);
        $this->person($data->organization, 'Other', ['job_title' => 'Video Editor']);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($assigned)->create();
        $line->role_label = 'Motion designer';
        $line->save();
        // A role-only line is not a person and does not match anyone
        ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization, ['role' => 'DESIGNER']);
        $wildcard = $this->team($data->organization, ['role' => '%']);

        // Assert
        $this->assertResponseCode($response, 200);
        $people = $this->byName($response);
        $this->assertCount(5, $people);
        $this->assertTrue($people['Titled']['matches']);
        $this->assertTrue($people['Assigned']['matches']);
        $this->assertFalse($people['Other']['matches']);
        $this->assertResponseCode($wildcard, 200);
        $this->assertFalse($this->byName($wildcard)['Titled']['matches']);
    }

    public function test_index_min_free_seconds_needs_the_free_time_in_every_week(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $busyLater = $this->person($data->organization, 'Busy Later', ['job_title' => 'Designer']);
        $free = $this->person($data->organization, 'Free', ['job_title' => 'Designer']);
        $this->person($data->organization, 'Free Editor', ['job_title' => 'Editor']);
        ProjectAllocation::factory()->forProject($project)->forMember($busyLater)
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 30 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($free)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 10 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $twoWeeks = $this->team($data->organization, ['from' => '2026-12-14', 'to' => '2026-12-21', 'min_free_seconds' => 15 * self::HOUR, 'role' => 'designer']);
        $firstWeek = $this->team($data->organization, ['from' => '2026-12-14', 'to' => '2026-12-14', 'min_free_seconds' => 15 * self::HOUR, 'role' => 'designer']);

        // Assert
        $this->assertResponseCode($twoWeeks, 200);
        $people = $this->byName($twoWeeks);
        $this->assertFalse($people['Busy Later']['matches']);
        $this->assertTrue($people['Free']['matches']);
        $this->assertFalse($people['Free Editor']['matches']);
        $this->assertResponseCode($firstWeek, 200);
        $this->assertTrue($this->byName($firstWeek)['Busy Later']['matches']);
    }

    public function test_index_returns_unassigned_roles_with_hours_in_the_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $archived = Project::factory()->forOrganization($data->organization)->archived()->create();
        $alice = $this->person($data->organization, 'Alice');
        $role = ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-12-07'), 3, 8 * self::HOUR)->create();
        // Outside the weeks, on an archived project, or a person line: not listed
        ProjectAllocation::factory()->forProject($project)->roleOnly('Editor')
            ->withWeeks(Carbon::parse('2027-06-07'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($archived)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($alice)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->team($data->organization);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'unassigned_roles');
        $response->assertJsonPath('unassigned_roles.0', [
            'allocation_id' => $role->getKey(),
            'project_id' => $project->getKey(),
            'project_name' => $project->name,
            'role_label' => 'Designer',
            'weeks' => ['2026-12-14' => 8 * self::HOUR, '2026-12-21' => 8 * self::HOUR],
        ]);
    }

    public function test_index_needs_the_same_number_of_queries_for_many_members_and_projects(): void
    {
        // Arrange
        $small = $this->createUserWithRole(Role::Manager);
        $big = $this->createUserWithRole(Role::Manager);
        $fill = function (Organization $organization, int $people, int $projects): void {
            $projectList = [];
            for ($i = 0; $i < $projects; $i++) {
                $projectList[] = $this->project($organization, $i % 2 === 0 ? PlanStatus::Approved : PlanStatus::Estimate);
                ProjectAllocation::factory()->forProject($projectList[$i])->roleOnly('Designer')
                    ->withWeeks(Carbon::parse('2026-12-14'), 2, 4 * self::HOUR)->create();
            }
            for ($i = 0; $i < $people; $i++) {
                $member = $this->person($organization, 'Person '.$i, [
                    'employment_type' => $i % 2 === 0 ? EmploymentType::Fte : EmploymentType::Freelance,
                    'job_title' => 'Designer',
                ]);
                MemberLeave::factory()->forMember($member)
                    ->between(Carbon::parse('2026-12-15'), Carbon::parse('2026-12-15'))
                    ->create();
                foreach ($projectList as $project) {
                    ProjectAllocation::factory()->forProject($project)->forMember($member)
                        ->withWeeks(Carbon::parse('2026-12-14'), 3, 5 * self::HOUR)->create();
                }
                TimeEntry::factory()->forMember($member)
                    ->startWithDuration(Carbon::parse('2026-12-14 09:00:00', 'UTC'), self::HOUR)->create();
            }
            OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
        };
        $fill($small->organization, 1, 1);
        $fill($big->organization, 8, 5);
        $query = ['mine' => 'false', 'role' => 'designer', 'min_free_seconds' => self::HOUR];
        Passport::actingAs($small->user);
        // Warm up caches of the first request (permissions, membership)
        $this->team($small->organization, $query);

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->team($small->organization, $query);
        $smallQueries = count(DB::getQueryLog());
        Passport::actingAs($big->user);
        $this->team($big->organization, $query);
        DB::flushQueryLog();
        $bigResponse = $this->team($big->organization, $query);
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $bigResponse->assertJsonCount(10, 'data');
        $bigResponse->assertJsonCount(5, 'unassigned_roles');
        $this->assertSame($smallQueries, $bigQueries);
    }
}
