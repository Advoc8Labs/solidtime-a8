<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Utilization;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\Utilization\UtilizationController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use App\Service\Utilization\UtilizationService;
use App\Service\Utilization\UtilizationSummaryService;
use App\Service\Utilization\UtilizationTargetService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(UtilizationController::class)]
#[UsesClass(UtilizationSummaryService::class)]
#[UsesClass(UtilizationService::class)]
#[UsesClass(UtilizationTargetService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class UtilizationSummaryEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    /** November 2026 has 21 weekdays: 5 h per week is 1 h per working day */
    private const int NOVEMBER_CAPACITY = 21 * self::HOUR;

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
     * A person with 5 hours per week (1 h per working day) and a target of 80%.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function person(Organization $organization, string $name, string $department = 'Creative', array $attributes = []): Member
    {
        $user = User::factory()->create(['name' => $name, 'timezone' => 'UTC']);

        return Member::factory()->forOrganization($organization)->forUser($user)->create([
            'department' => $department,
            'weekly_capacity' => 5 * self::HOUR,
            'utilization_target' => 80,
            ...$attributes,
        ]);
    }

    private function track(Member $member, Project $project, string $start, int $seconds, bool $billable): void
    {
        TimeEntry::factory()->forMember($member)->forProject($project)
            ->startWithDuration(Carbon::parse($start, 'UTC'), $seconds)
            ->state(['billable' => $billable])->create();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function url(Organization $organization, array $query = []): string
    {
        return route('api.v1.utilization.summary', [$organization->getKey(), ...$query]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function memberUrl(Organization $organization, Member $member, array $query = []): string
    {
        return route('api.v1.utilization.summary.members.show', [$organization->getKey(), $member->getKey(), ...$query]);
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

    public function test_summary_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $response->assertForbidden();
    }

    public function test_employee_can_only_see_their_own_row_and_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->person($data->organization, 'Other');
        Passport::actingAs($data->user);

        // Act
        $everyone = $this->getJson($this->url($data->organization));
        $own = $this->getJson($this->url($data->organization, ['member_id' => $data->member->getKey()]));
        $otherProjects = $this->getJson($this->memberUrl($data->organization, $other));
        $ownProjects = $this->getJson($this->memberUrl($data->organization, $data->member));

        // Assert
        $everyone->assertForbidden();
        $this->assertResponseCode($own, 200);
        $own->assertJsonCount(1, 'data.people');
        $otherProjects->assertForbidden();
        $this->assertResponseCode($ownProjects, 200);
    }

    #[DataProvider('rolesThatCanViewAll')]
    public function test_month_summary_has_one_row_per_person_of_the_department_with_bands(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $internal = Project::factory()->forOrganization($data->organization)->create(['is_internal' => true]);
        $green = $this->person($data->organization, 'Alex Green');
        $amber = $this->person($data->organization, 'Blair Amber');
        $red = $this->person($data->organization, 'Casey Red');
        $ops = $this->person($data->organization, 'Drew Ops', 'Operations');
        // 84% (≥ 80): green; 76% (4 points under): amber; 48%: red
        $this->track($green, $client, '2026-11-10 09:00:00', (int) round(self::NOVEMBER_CAPACITY * 0.84), true);
        $this->track($green, $client, '2026-11-11 09:00:00', 2 * self::HOUR, false);
        $this->track($green, $internal, '2026-11-12 09:00:00', 3 * self::HOUR, true);
        $this->track($amber, $client, '2026-11-10 09:00:00', (int) round(self::NOVEMBER_CAPACITY * 0.76), true);
        $this->track($red, $client, '2026-11-10 09:00:00', (int) round(self::NOVEMBER_CAPACITY * 0.48), true);
        $this->track($ops, $client, '2026-11-10 09:00:00', self::NOVEMBER_CAPACITY, true);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['period' => '2026-11', 'department' => 'creative']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.period', '2026-11');
        $response->assertJsonPath('data.period_type', 'month');
        $response->assertJsonPath('data.months', ['2026-11']);
        $response->assertJsonPath('data.is_partial', false);
        $response->assertJsonPath('data.amber_points', 10);
        $this->assertSame(['Alex Green', 'Blair Amber', 'Casey Red'], array_column($response->json('data.people'), 'name'));
        $response->assertJsonPath('data.people.0.capacity_seconds', self::NOVEMBER_CAPACITY);
        $response->assertJsonPath('data.people.0.billable_seconds', (int) round(self::NOVEMBER_CAPACITY * 0.84));
        // Non-billable includes the internal time
        $response->assertJsonPath('data.people.0.non_billable_seconds', 5 * self::HOUR);
        $response->assertJsonPath('data.people.0.internal_seconds', 3 * self::HOUR);
        $response->assertJsonPath('data.people.0.tracked_seconds', (int) round(self::NOVEMBER_CAPACITY * 0.84) + 5 * self::HOUR);
        $response->assertJsonPath('data.people.0.utilization', 84);
        $response->assertJsonPath('data.people.0.target', 80);
        $response->assertJsonPath('data.people.0.target_source', 'member');
        $response->assertJsonPath('data.people.0.variance', 4);
        $response->assertJsonPath('data.people.0.band', 'green');
        $response->assertJsonPath('data.people.1.variance', -4);
        $response->assertJsonPath('data.people.1.band', 'amber');
        $response->assertJsonPath('data.people.2.variance', -32);
        $response->assertJsonPath('data.people.2.band', 'red');
        $response->assertJsonPath('data.totals.capacity_seconds', 3 * self::NOVEMBER_CAPACITY);
        $response->assertJsonPath('data.totals.utilization', 69);
        $response->assertJsonPath('data.totals.target', 80);
        $response->assertJsonPath('data.totals.band', 'red');
    }

    public function test_quarter_summary_adds_up_the_months_up_to_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $member = $this->person($data->organization, 'Sam Carter');
        $this->track($member, $project, '2026-10-06 09:00:00', 4 * self::HOUR, true);
        $this->track($member, $project, '2026-11-10 09:00:00', 6 * self::HOUR, true);
        $this->track($member, $project, '2026-12-08 09:00:00', 2 * self::HOUR, false);
        Passport::actingAs($data->user);

        // Act
        $quarter = $this->getJson($this->url($data->organization, ['period' => '2026-Q4']));
        $months = $this->getJson(route('api.v1.utilization.index', [$data->organization->getKey(), 'from' => '2026-10', 'to' => '2026-12']));
        $future = $this->getJson($this->url($data->organization, ['period' => '2027-Q1']));

        // Assert
        $this->assertResponseCode($quarter, 200);
        $quarter->assertJsonPath('data.period_type', 'quarter');
        $quarter->assertJsonPath('data.months', ['2026-10', '2026-11', '2026-12']);
        $quarter->assertJsonPath('data.counted_months', ['2026-10', '2026-11', '2026-12']);
        $quarter->assertJsonPath('data.is_partial', true);
        $capacity = array_sum(array_map(
            fn (array $month): int => $month['capacity_seconds'],
            $months->json('data.people.0.months')
        ));
        $quarter->assertJsonPath('data.people.0.capacity_seconds', $capacity);
        $quarter->assertJsonPath('data.people.0.billable_seconds', 10 * self::HOUR);
        $quarter->assertJsonPath('data.people.0.non_billable_seconds', 2 * self::HOUR);
        $quarter->assertJsonPath('data.people.0.utilization', (int) round(10 * self::HOUR * 100 / $capacity));
        $this->assertResponseCode($future, 200);
        $future->assertJsonPath('data.counted_months', []);
        $future->assertJsonPath('data.people.0.capacity_seconds', 0);
        $future->assertJsonPath('data.people.0.utilization', null);
        $future->assertJsonPath('data.people.0.band', 'none');
    }

    public function test_partial_month_has_utilization_to_date_and_the_band_uses_it(): void
    {
        // Arrange: 1 h per working day; 12 working days up to wednesday 2026-12-16, 23 in the month
        $data = $this->createUserWithRole(Role::Manager);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $member = $this->person($data->organization, 'Sam Carter');
        $this->track($member, $project, '2026-12-02 09:00:00', 9 * self::HOUR, true);
        Passport::actingAs($data->user);

        // Act
        $current = $this->getJson($this->url($data->organization, ['period' => '2026-12', 'department' => 'Creative']));
        $past = $this->getJson($this->url($data->organization, ['period' => '2026-11', 'department' => 'Creative']));

        // Assert
        $this->assertResponseCode($current, 200);
        $current->assertJsonPath('data.is_partial', true);
        $current->assertJsonPath('data.people.0.capacity_seconds', 23 * self::HOUR);
        $current->assertJsonPath('data.people.0.capacity_to_date_seconds', 12 * self::HOUR);
        $current->assertJsonPath('data.people.0.utilization', 39);
        $current->assertJsonPath('data.people.0.utilization_to_date', 75);
        $current->assertJsonPath('data.people.0.variance_to_date', -5);
        // 75% is 5 points under the target of 80%: amber, although the full month (39%) would be red
        $current->assertJsonPath('data.people.0.band', 'amber');
        $current->assertJsonPath('data.totals.capacity_to_date_seconds', 12 * self::HOUR);
        $current->assertJsonPath('data.totals.utilization_to_date', 75);
        $this->assertResponseCode($past, 200);
        $past->assertJsonPath('data.people.0.capacity_to_date_seconds', self::NOVEMBER_CAPACITY);
        $past->assertJsonPath('data.people.0.utilization_to_date', $past->json('data.people.0.utilization'));
    }

    public function test_summary_uses_the_amber_points_of_the_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $data->organization->utilization_amber_points = 3;
        $data->organization->save();
        $project = Project::factory()->forOrganization($data->organization)->billable()->create();
        $member = $this->person($data->organization, 'Blair Amber');
        $this->track($member, $project, '2026-11-10 09:00:00', (int) round(self::NOVEMBER_CAPACITY * 0.76), true);
        Passport::actingAs($data->user);

        // Act
        $summary = $this->getJson($this->url($data->organization, ['period' => '2026-11']));
        $grid = $this->getJson(route('api.v1.utilization.index', [$data->organization->getKey(), 'from' => '2026-11', 'to' => '2026-11']));

        // Assert: 4 points under is more than 3, so red, and the monthly grid flags it too
        $this->assertResponseCode($summary, 200);
        $summary->assertJsonPath('data.amber_points', 3);
        $summary->assertJsonPath('data.people.0.band', 'red');
        $this->assertContains('under_target', $grid->json('data.people.0.months.2026-11.flags'));
    }

    public function test_summary_hides_placeholders_by_default(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->person($data->organization, 'Real Person');
        $placeholderUser = User::factory()->placeholder()->create(['name' => 'Imported Person']);
        Member::factory()->forOrganization($data->organization)->forUser($placeholderUser)->role(Role::Placeholder)->create(['department' => 'Creative']);
        Passport::actingAs($data->user);

        // Act
        $default = $this->getJson($this->url($data->organization, ['department' => 'Creative']));
        $with = $this->getJson($this->url($data->organization, ['department' => 'Creative', 'include_placeholders' => 'true']));

        // Assert
        $this->assertSame(['Real Person'], array_column($default->json('data.people'), 'name'));
        $this->assertCount(2, $with->json('data.people'));
    }

    public function test_member_projects_add_up_the_months_of_the_period(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $member = $this->person($data->organization, 'Sam Carter');
        $website = Project::factory()->forOrganization($data->organization)->billable()->create(['name' => 'Website']);
        $pitch = Project::factory()->forOrganization($data->organization)->create(['name' => 'Pitch', 'is_internal' => true]);
        $this->track($member, $website, '2026-10-06 09:00:00', 4 * self::HOUR, true);
        $this->track($member, $website, '2026-11-10 09:00:00', 3 * self::HOUR, true);
        $this->track($member, $website, '2026-11-11 09:00:00', 1 * self::HOUR, false);
        $this->track($member, $pitch, '2026-11-12 09:00:00', 2 * self::HOUR, false);
        TimeEntry::factory()->forMember($member)->forProject(null)
            ->startWithDuration(Carbon::parse('2026-12-01 09:00:00', 'UTC'), self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $member, ['period' => '2026-Q4']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.period', '2026-Q4');
        $this->assertSame(['Website', 'Pitch', 'No project'], array_column($response->json('data.projects'), 'name'));
        $response->assertJsonPath('data.projects.0.billable_seconds', 7 * self::HOUR);
        $response->assertJsonPath('data.projects.0.non_billable_seconds', self::HOUR);
        $response->assertJsonPath('data.projects.1.internal_seconds', 2 * self::HOUR);
        $response->assertJsonPath('data.projects.2.project_id', null);
        $response->assertJsonPath('data.projects.2.internal_seconds', self::HOUR);
    }

    public function test_member_projects_fail_for_a_member_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $other = $this->person(Organization::factory()->create(), 'Outsider');
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->memberUrl($data->organization, $other));

        // Assert
        $response->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPeriods(): array
    {
        return [
            'month 13' => ['2026-13'],
            'quarter 5' => ['2026-Q5'],
            'no year' => ['Q4'],
            'date' => ['2026-11-01'],
        ];
    }

    #[DataProvider('invalidPeriods')]
    public function test_summary_validates_the_period(string $period): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['period' => $period]));

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['period']);
    }
}
