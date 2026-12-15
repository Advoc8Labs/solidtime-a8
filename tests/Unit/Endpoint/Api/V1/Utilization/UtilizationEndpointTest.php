<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Utilization;

use App\Enums\ContractCapPeriod;
use App\Enums\EmploymentType;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Utilization\UtilizationController;
use App\Models\Client;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\UtilizationTargetDefault;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use App\Service\Utilization\UtilizationService;
use App\Service\Utilization\UtilizationTargetService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(UtilizationController::class)]
#[UsesClass(UtilizationService::class)]
#[UsesClass(UtilizationTargetService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class UtilizationEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        // A wednesday: the current month is 2026-12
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
    private function person(Organization $organization, string $name, array $attributes = []): Member
    {
        $user = User::factory()->create(['name' => $name, 'timezone' => 'UTC']);

        return Member::factory()->forOrganization($organization)->forUser($user)->create($attributes);
    }

    /**
     * Billable time with a rate in november, and a plan line in december and january.
     */
    private function workOn(Member $member, Project $project): void
    {
        ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 6, 10 * self::HOUR)->create();
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-11-10 09:00:00', 'UTC'), 2 * self::HOUR)
            ->state(['billable' => true, 'billable_rate' => 10000])->create();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function url(Organization $organization, array $query = []): string
    {
        return route('api.v1.utilization.index', [$organization->getKey(), ...$query]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function memberUrl(Organization $organization, Member $member, array $query = []): string
    {
        return route('api.v1.utilization.members.show', [$organization->getKey(), $member->getKey(), ...$query]);
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function rolesThatCanViewAll(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
            'manager' => [Role::Manager],
        ];
    }

    public function test_report_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $response->assertForbidden();
    }

    #[DataProvider('rolesThatCanViewAll')]
    public function test_report_returns_people_months_and_totals_with_money_for_roles_that_can_view_all(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Senior Designer', 80)->create();
        $member = $this->person($data->organization, 'Sam Carter', [
            'job_title' => 'Senior Designer',
            'department' => 'Creative',
            'cost_rate' => 5000,
            'contract_cap_seconds' => 288000,
            'contract_cap_period' => ContractCapPeriod::Month,
        ]);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->workOn($member, $project);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-11', 'to' => '2027-01']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.months', ['2026-11', '2026-12', '2027-01']);
        $response->assertJsonPath('data.current_month', '2026-12');
        // The person with a department comes before the people without one
        $response->assertJsonPath('data.people.0.member_id', $member->getKey());
        $response->assertJsonPath('data.people.0.name', 'Sam Carter');
        $response->assertJsonPath('data.people.0.job_title', 'Senior Designer');
        $response->assertJsonPath('data.people.0.department', 'Creative');
        $response->assertJsonPath('data.people.0.employment_type', 'fte');
        $response->assertJsonPath('data.people.0.is_placeholder', false);
        $response->assertJsonPath('data.people.0.target', 80);
        $response->assertJsonPath('data.people.0.target_source', 'job_title');
        $response->assertJsonPath('data.people.0.contract_cap', ['seconds' => 288000, 'period' => 'month']);
        $response->assertJsonPath('data.people.0.plan_accuracy', 0);
        $response->assertJsonPath('data.people.0.months.2026-11.capacity_seconds', 168 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-11.target_seconds', intdiv(168 * self::HOUR * 80, 100));
        $response->assertJsonPath('data.people.0.months.2026-11.actual_billable_seconds', 2 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-11.utilization', 1);
        $response->assertJsonPath('data.people.0.months.2026-11.variance', -79);
        $response->assertJsonPath('data.people.0.months.2026-11.contract_cap_used_seconds', 2 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-11.flags', ['under_target']);
        $response->assertJsonPath('data.people.0.months.2026-11.money', ['revenue' => 20000, 'cost' => 10000, 'margin' => 10000]);
        // Past months: the figures to date are the full month; current month: 12 working days up to wednesday the 16th
        $response->assertJsonPath('data.people.0.months.2026-11.capacity_to_date_seconds', 168 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-11.utilization_to_date', 1);
        $response->assertJsonPath('data.people.0.months.2026-11.variance_to_date', -79);
        $response->assertJsonPath('data.people.0.months.2026-12.capacity_seconds', 184 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-12.capacity_to_date_seconds', 96 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2026-12.utilization_to_date', 0);
        $response->assertJsonPath('data.people.0.months.2027-01.capacity_to_date_seconds', 0);
        $response->assertJsonPath('data.people.0.months.2027-01.utilization_to_date', null);
        // The week of 2026-12-28 is split: 4 working days in december, 1 in january
        $response->assertJsonPath('data.people.0.months.2026-12.planned_billable_seconds', 38 * self::HOUR);
        $response->assertJsonPath('data.people.0.months.2027-01.utilization', null);
        $response->assertJsonPath('data.people.0.months.2027-01.planned_billable_seconds', 22 * self::HOUR);
        // The viewer (and the owner for other roles) have no department
        $peopleCount = $role === Role::Owner ? 2 : 3;
        $response->assertJsonCount($peopleCount, 'data.people');
        $response->assertJsonPath('data.totals.2026-11.capacity_seconds', $peopleCount * 168 * self::HOUR);
        $response->assertJsonPath('data.totals.2026-11.actual_billable_seconds', 2 * self::HOUR);
        $response->assertJsonPath('data.totals.2026-11.flags', []);
        $response->assertJsonPath('data.totals.2026-11.money.revenue', 20000);
        $response->assertJsonPath('data.totals.2026-12.capacity_to_date_seconds', $peopleCount * 96 * self::HOUR);
    }

    public function test_report_defaults_to_three_months_before_and_two_months_after_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.months', ['2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02']);
    }

    public function test_report_hides_money_without_the_view_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['utilization:view:all']);
        $member = $this->person($data->organization, 'Sam', ['cost_rate' => 5000]);
        $this->workOn($member, Project::factory()->forOrganization($data->organization)->billable()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-11', 'to' => '2026-11', 'member_id' => $member->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.people.0.months.2026-11.actual_billable_seconds', 2 * self::HOUR);
        $response->assertJsonMissingPath('data.people.0.months.2026-11.money');
        $response->assertJsonMissingPath('data.totals.2026-11.money');
    }

    public function test_employee_can_view_their_own_row_without_money(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $data->member->update(['cost_rate' => 5000]);
        $this->workOn($data->member, Project::factory()->forOrganization($data->organization)->billable()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-11', 'to' => '2026-11', 'member_id' => $data->member->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.people');
        $response->assertJsonPath('data.people.0.member_id', $data->member->getKey());
        $response->assertJsonPath('data.people.0.months.2026-11.actual_billable_seconds', 2 * self::HOUR);
        $response->assertJsonMissingPath('data.people.0.months.2026-11.money');
        $response->assertJsonMissingPath('data.totals.2026-11.money');
    }

    public function test_employee_cannot_view_the_full_report_or_other_people(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->person($data->organization, 'Other');
        Passport::actingAs($data->user);

        // Act
        $fullReport = $this->getJson($this->url($data->organization));
        $otherRow = $this->getJson($this->url($data->organization, ['member_id' => $other->getKey()]));
        $otherDetail = $this->getJson($this->memberUrl($data->organization, $other));

        // Assert
        $fullReport->assertForbidden();
        $otherRow->assertForbidden();
        $otherDetail->assertForbidden();
    }

    public function test_report_filters_by_department_type_and_placeholders(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $creative = $this->person($data->organization, 'Ada', ['department' => 'Creative']);
        $this->person($data->organization, 'Bea', ['department' => 'Accounts']);
        $crew = $this->person($data->organization, 'Cy', ['department' => 'Creative', 'employment_type' => EmploymentType::Crew]);
        $placeholderUser = User::factory()->placeholder()->create(['name' => 'Designer TBD']);
        Member::factory()->forOrganization($data->organization)->forUser($placeholderUser)->create(['department' => 'Creative']);
        Passport::actingAs($data->user);

        // Act
        $byDepartment = $this->getJson($this->url($data->organization, ['department' => 'creative', 'include_placeholders' => 'false']));
        $byType = $this->getJson($this->url($data->organization, ['type' => 'crew']));
        $withPlaceholders = $this->getJson($this->url($data->organization, ['department' => 'Creative']));

        // Assert
        $this->assertResponseCode($byDepartment, 200);
        $byDepartment->assertJsonCount(2, 'data.people');
        $byDepartment->assertJsonPath('data.people.0.member_id', $creative->getKey());
        $byDepartment->assertJsonPath('data.people.1.member_id', $crew->getKey());
        $byType->assertJsonCount(1, 'data.people');
        $byType->assertJsonPath('data.people.0.member_id', $crew->getKey());
        $withPlaceholders->assertJsonCount(3, 'data.people');
    }

    public function test_report_fails_if_to_is_before_from(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-12', 'to' => '2026-11']));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['to']);
    }

    public function test_report_allows_at_most_24_months_after_from(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        Passport::actingAs($data->user);

        // Act
        $tooLong = $this->getJson($this->url($data->organization, ['from' => '2025-01', 'to' => '2027-02']));
        $longest = $this->getJson($this->url($data->organization, ['from' => '2025-01', 'to' => '2027-01']));

        // Assert
        $tooLong->assertUnprocessable();
        $tooLong->assertJsonValidationErrors(['to']);
        $this->assertResponseCode($longest, 200);
        $longest->assertJsonCount(25, 'data.months');
    }

    public function test_report_fails_for_an_invalid_month_or_a_member_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $otherMember = Member::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $invalidMonth = $this->getJson($this->url($data->organization, ['from' => '2026-13']));
        $otherOrganization = $this->getJson($this->url($data->organization, ['member_id' => $otherMember->getKey()]));

        // Assert
        $invalidMonth->assertUnprocessable();
        $invalidMonth->assertJsonValidationErrors(['from']);
        $otherOrganization->assertUnprocessable();
        $otherOrganization->assertJsonValidationErrors(['member_id']);
    }

    public function test_member_detail_returns_the_month_and_the_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $member = $this->person($data->organization, 'Sam', ['cost_rate' => 5000]);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $planned = Project::factory()->forOrganization($data->organization)->billable()->forClient($client)->create(['name' => 'Campaign']);
        $unplanned = Project::factory()->forOrganization($data->organization)->create(['name' => 'Pitch', 'is_internal' => true]);
        ProjectAllocation::factory()->forProject($planned)->forMember($member)
            ->withWeeks(Carbon::parse('2026-11-02'), 2, 10 * self::HOUR)->create();
        TimeEntry::factory()->forMember($member)->forProject($planned)
            ->startWithDuration(Carbon::parse('2026-11-03 09:00:00', 'UTC'), 12 * self::HOUR)
            ->state(['billable' => true, 'billable_rate' => 10000])->create();
        TimeEntry::factory()->forMember($member)->forProject($unplanned)
            ->startWithDuration(Carbon::parse('2026-11-04 09:00:00', 'UTC'), 3 * self::HOUR)
            ->state(['billable' => false])->create();
        TimeEntry::factory()->forMember($member)->forProject(null)
            ->startWithDuration(Carbon::parse('2026-11-05 09:00:00', 'UTC'), self::HOUR)
            ->state(['billable' => false])->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $member, ['month' => '2026-11']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.month', '2026-11');
        $response->assertJsonPath('data.current_month', '2026-12');
        $response->assertJsonPath('data.person.member_id', $member->getKey());
        $response->assertJsonMissingPath('data.person.months');
        // Week of 2026-11-02: |12 − 10| + week of 2026-11-09: |0 − 10| + pitch |3 − 0| over 20 planned
        $response->assertJsonPath('data.person.plan_accuracy', 25);
        $response->assertJsonPath('data.figures.actual_billable_seconds', 12 * self::HOUR);
        $response->assertJsonPath('data.figures.actual_internal_seconds', 4 * self::HOUR);
        $response->assertJsonPath('data.figures.money', ['revenue' => 120000, 'cost' => 80000, 'margin' => 40000]);
        $response->assertJsonPath('data.no_project_seconds', self::HOUR);
        $response->assertJsonCount(2, 'data.projects');
        $response->assertJsonPath('data.projects.0', [
            'project_id' => $planned->getKey(),
            'name' => 'Campaign',
            'color' => $planned->color,
            'client_name' => 'Acme',
            'is_internal' => false,
            'is_billable' => true,
            'planned_firm_seconds' => 20 * self::HOUR,
            'planned_tentative_seconds' => 0,
            'actual_billable_seconds' => 12 * self::HOUR,
            'actual_non_billable_seconds' => 0,
            'actual_internal_seconds' => 0,
            'on_plan' => true,
        ]);
        $response->assertJsonPath('data.projects.1.project_id', $unplanned->getKey());
        $response->assertJsonPath('data.projects.1.client_name', null);
        $response->assertJsonPath('data.projects.1.is_internal', true);
        $response->assertJsonPath('data.projects.1.actual_internal_seconds', 3 * self::HOUR);
        $response->assertJsonPath('data.projects.1.on_plan', false);
    }

    public function test_member_detail_defaults_to_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $data->member));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.month', '2026-12');
        $response->assertJsonPath('data.projects', []);
    }

    public function test_employee_can_view_their_own_detail_without_money(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->workOn($data->member, Project::factory()->forOrganization($data->organization)->billable()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $data->member, ['month' => '2026-11']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.figures.actual_billable_seconds', 2 * self::HOUR);
        $response->assertJsonMissingPath('data.figures.money');
    }

    public function test_member_detail_fails_for_a_member_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $otherMember = Member::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $otherMember));

        // Assert
        $response->assertForbidden();
    }

    public function test_member_detail_fails_for_an_invalid_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $data->member, ['month' => '2026-1']));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['month']);
    }

    public function test_report_needs_the_same_number_of_queries_for_many_people_and_months(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        UtilizationTargetDefault::factory()->forOrganization($organization)->forDepartment('Big', 70)->create();
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
        $project = Project::factory()->forOrganization($organization)->billable()->create();
        $createPerson = function (string $department, int $index) use ($organization, $project): void {
            $member = $this->person($organization, $department.' '.$index, [
                'department' => $department,
                'cost_rate' => 5000,
                'contract_cap_seconds' => 100 * self::HOUR,
                'contract_cap_period' => $index % 2 === 0 ? ContractCapPeriod::Month : ContractCapPeriod::Contract,
            ]);
            $this->workOn($member, $project);
            MemberLeave::factory()->forMember($member)
                ->between(Carbon::parse('2026-12-08'), Carbon::parse('2026-12-09'))
                ->create();
            TimeEntry::factory()->forMember($member)->forProject(null)
                ->startWithDuration(Carbon::parse('2026-12-09 09:00:00', 'UTC'), self::HOUR)->create();
        };
        $createPerson('Small', 0);
        for ($i = 0; $i < 8; $i++) {
            $createPerson('Big', $i);
        }
        Passport::actingAs($data->user);
        // Warm up caches of the first request (permissions, membership)
        $this->getJson($this->url($organization, ['department' => 'Small']));

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->getJson($this->url($organization, ['department' => 'Small', 'from' => '2026-12', 'to' => '2026-12']));
        $smallQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $bigResponse = $this->getJson($this->url($organization, ['department' => 'Big', 'from' => '2026-01', 'to' => '2027-12']));
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $bigResponse->assertJsonCount(8, 'data.people');
        $bigResponse->assertJsonCount(24, 'data.months');
        $this->assertSame($smallQueries, $bigQueries);
    }
}
