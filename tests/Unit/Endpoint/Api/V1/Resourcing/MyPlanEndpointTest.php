<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\EmploymentType;
use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\MyPlanController;
use App\Models\Client;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\MyPlanService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(MyPlanController::class)]
#[UsesClass(MyPlanService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(WeekService::class)]
class MyPlanEndpointTest extends ApiEndpointTestAbstract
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

    private function approvedProject(Organization $organization, array $attributes = []): Project
    {
        return Project::factory()->forOrganization($organization)->create([
            'plan_status' => PlanStatus::Approved,
            ...$attributes,
        ]);
    }

    private function employee(string $timezone = 'UTC'): object
    {
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->timezone = $timezone;
        $data->user->save();

        return $data;
    }

    public function test_show_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_fails_for_an_organization_the_user_is_not_a_member_of(): void
    {
        // Arrange
        $data = $this->employee();
        $otherOrganization = Organization::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$otherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_fails_for_an_invalid_week(): void
    {
        // Arrange
        $data = $this->employee();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey(), 'week' => '16.12.2026']));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['week']);
    }

    public function test_show_returns_an_empty_plan_without_lines(): void
    {
        // Arrange
        $data = $this->employee();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.week_start', '2026-12-14');
        $response->assertJsonPath('data.capacity_seconds', 40 * self::HOUR);
        $response->assertJsonPath('data.lines', []);
        $response->assertJsonPath('data.unplanned_logged_seconds', 0);
        $response->assertJsonCount(4, 'data.coming_up');
        $response->assertJsonPath('data.coming_up.0', ['week_start' => '2026-12-21', 'planned_seconds' => 0, 'capacity_seconds' => 40 * self::HOUR]);
        $response->assertJsonPath('data.coming_up.3.week_start', '2027-01-11');
    }

    public function test_employee_sees_only_their_own_lines_without_money_fields(): void
    {
        // Arrange
        $data = $this->employee();
        $project = $this->approvedProject($data->organization, ['billable_rate' => 10000, 'is_billable' => true]);
        $colleague = Member::factory()->forOrganization($data->organization)->create(['cost_rate' => 5000]);
        $ownLine = ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($colleague)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 20 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($project)->roleOnly()
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 20 * self::HOUR)->create();
        TimeEntry::factory()->forMember($colleague)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-15 08:00:00', 'UTC'), 3 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.allocation_id', $ownLine->getKey());
        $response->assertJsonPath('data.lines.0.planned_seconds', 8 * self::HOUR);
        $response->assertJsonPath('data.lines.0.logged_seconds', 0);
        $response->assertJsonPath('data.unplanned_logged_seconds', 0);
        // Colleague and role lines are not part of the coming weeks either
        $response->assertJsonPath('data.coming_up.0.planned_seconds', 0);
        $response->assertJsonMissingPath('data.lines.0.bill_rate');
        $response->assertJsonMissingPath('data.lines.0.cost_rate');
        $response->assertJsonMissingPath('data.lines.0.total_billable');
        $response->assertJsonMissingPath('data.lines.0.total_cost');
    }

    public function test_show_is_isolated_from_other_organizations_of_the_same_user(): void
    {
        // Arrange
        $data = $this->employee();
        $otherOrganization = Organization::factory()->create();
        $otherMember = Member::factory()->forOrganization($otherOrganization)->forUser($data->user)->role(Role::Employee)->create();
        $otherProject = $this->approvedProject($otherOrganization);
        ProjectAllocation::factory()->forProject($otherProject)->forMember($otherMember)
            ->withWeeks(Carbon::parse('2026-12-14'), 3, 10 * self::HOUR)->create();
        TimeEntry::factory()->forMember($otherMember)->forProject($otherProject)
            ->startWithDuration(Carbon::parse('2026-12-15 08:00:00', 'UTC'), 2 * self::HOUR)->create();
        $project = $this->approvedProject($data->organization);
        $ownLine = ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 5 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.allocation_id', $ownLine->getKey());
        $response->assertJsonPath('data.unplanned_logged_seconds', 0);
        $response->assertJsonPath('data.coming_up.0.planned_seconds', 0);
    }

    public function test_show_returns_planned_logged_and_left_time_per_line_sorted_by_time_left(): void
    {
        // Arrange
        $data = $this->employee();
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $brand = $this->approvedProject($data->organization, ['name' => 'Brand refresh', 'color' => '#ef5350', 'client_id' => $client->getKey()]);
        $video = $this->approvedProject($data->organization, ['name' => 'Video', 'color' => '#42a5f5']);
        $done = $this->approvedProject($data->organization, ['name' => 'Done']);
        $unplanned = $this->approvedProject($data->organization, ['name' => 'Unplanned']);
        $later = $this->approvedProject($data->organization, ['name' => 'Later']);
        $brandLine = ProjectAllocation::factory()->forProject($brand)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 3, 16 * self::HOUR)->create();
        $videoLine = ProjectAllocation::factory()->forProject($video)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 6 * self::HOUR)->create();
        $doneLine = ProjectAllocation::factory()->forProject($done)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 2 * self::HOUR)->create();
        // A line without time this week is not listed, its time this week counts as unplanned
        ProjectAllocation::factory()->forProject($later)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-28'), 1, 4 * self::HOUR)->create();
        // 12h on the brand project, one of them in a running entry
        TimeEntry::factory()->forMember($data->member)->forProject($brand)
            ->startWithDuration(Carbon::parse('2026-12-14 08:00:00', 'UTC'), 11 * self::HOUR)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($brand)
            ->start(Carbon::parse('2026-12-16 11:00:00', 'UTC'))->active()->create();
        // Over the plan: nothing left
        TimeEntry::factory()->forMember($data->member)->forProject($done)
            ->startWithDuration(Carbon::parse('2026-12-15 08:00:00', 'UTC'), 3 * self::HOUR)->create();
        // Unplanned: other projects and no project; breaks and other weeks do not count
        TimeEntry::factory()->forMember($data->member)->forProject($unplanned)
            ->startWithDuration(Carbon::parse('2026-12-15 12:00:00', 'UTC'), self::HOUR)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($later)
            ->startWithDuration(Carbon::parse('2026-12-15 13:00:00', 'UTC'), self::HOUR)->create();
        TimeEntry::factory()->forMember($data->member)
            ->startWithDuration(Carbon::parse('2026-12-15 14:00:00', 'UTC'), self::HOUR / 2)->create();
        TimeEntry::factory()->forMember($data->member)->isBreak()
            ->startWithDuration(Carbon::parse('2026-12-15 15:00:00', 'UTC'), self::HOUR)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($brand)
            ->startWithDuration(Carbon::parse('2026-12-08 08:00:00', 'UTC'), 5 * self::HOUR)->create();
        // Leave reduces the capacity of a coming week
        MemberLeave::factory()->forMember($data->member)
            ->between(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22'))
            ->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.week_start', '2026-12-14');
        $response->assertJsonPath('data.capacity_seconds', 40 * self::HOUR);
        $response->assertJsonCount(3, 'data.lines');
        $response->assertJsonPath('data.lines.0', [
            'allocation_id' => $videoLine->getKey(),
            'project_id' => $video->getKey(),
            'project_name' => 'Video',
            'project_color' => '#42a5f5',
            'client_name' => null,
            'planned_seconds' => 6 * self::HOUR,
            'logged_seconds' => 0,
            'left_seconds' => 6 * self::HOUR,
            'is_tentative' => false,
        ]);
        $response->assertJsonPath('data.lines.1', [
            'allocation_id' => $brandLine->getKey(),
            'project_id' => $brand->getKey(),
            'project_name' => 'Brand refresh',
            'project_color' => '#ef5350',
            'client_name' => 'Acme',
            'planned_seconds' => 16 * self::HOUR,
            'logged_seconds' => 12 * self::HOUR,
            'left_seconds' => 4 * self::HOUR,
            'is_tentative' => false,
        ]);
        $response->assertJsonPath('data.lines.2.allocation_id', $doneLine->getKey());
        $response->assertJsonPath('data.lines.2.logged_seconds', 3 * self::HOUR);
        $response->assertJsonPath('data.lines.2.left_seconds', 0);
        $response->assertJsonPath('data.unplanned_logged_seconds', (int) (2.5 * self::HOUR));
        $response->assertJsonPath('data.coming_up', [
            ['week_start' => '2026-12-21', 'planned_seconds' => 16 * self::HOUR, 'capacity_seconds' => 24 * self::HOUR],
            ['week_start' => '2026-12-28', 'planned_seconds' => 20 * self::HOUR, 'capacity_seconds' => 40 * self::HOUR],
            ['week_start' => '2027-01-04', 'planned_seconds' => 0, 'capacity_seconds' => 40 * self::HOUR],
            ['week_start' => '2027-01-11', 'planned_seconds' => 0, 'capacity_seconds' => 40 * self::HOUR],
        ]);
    }

    public function test_show_normalises_the_requested_week_to_its_monday(): void
    {
        // Arrange
        $data = $this->employee();
        $project = $this->approvedProject($data->organization);
        ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-28'), 1, 7 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey(), 'week' => '2027-01-03']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.week_start', '2026-12-28');
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.planned_seconds', 7 * self::HOUR);
        $response->assertJsonPath('data.coming_up.0.week_start', '2027-01-04');
    }

    public function test_show_uses_the_week_of_today_in_the_timezone_of_the_user(): void
    {
        // Arrange: sunday 23:30 UTC is already monday in Vienna
        Carbon::setTestNow(Carbon::parse('2026-12-20 23:30:00', 'UTC'));
        $vienna = $this->employee('Europe/Vienna');
        $utc = $this->employee('UTC');

        // Act
        Passport::actingAs($vienna->user);
        $viennaResponse = $this->getJson(route('api.v1.resourcing.me', [$vienna->organization->getKey()]));
        Passport::actingAs($utc->user);
        $utcResponse = $this->getJson(route('api.v1.resourcing.me', [$utc->organization->getKey()]));

        // Assert
        $this->assertResponseCode($viennaResponse, 200);
        $viennaResponse->assertJsonPath('data.week_start', '2026-12-21');
        $this->assertResponseCode($utcResponse, 200);
        $utcResponse->assertJsonPath('data.week_start', '2026-12-14');
    }

    public function test_show_groups_logged_time_by_the_iso_week_in_the_timezone_of_the_user(): void
    {
        // Arrange
        $data = $this->employee('Europe/Vienna');
        $project = $this->approvedProject($data->organization);
        ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 10 * self::HOUR)->create();
        // Sunday 23:30 UTC is monday 00:30 in Vienna: this week
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-13 23:30:00', 'UTC'), self::HOUR)->create();
        // Sunday 22:30 UTC is sunday 23:30 in Vienna: next week does not start yet, this week
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-20 22:30:00', 'UTC'), self::HOUR / 2)->create();
        // Sunday 23:15 UTC on the 20th is monday in Vienna: next week
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-20 23:15:00', 'UTC'), self::HOUR / 4)->create();
        // Sunday 22:00 UTC on the 13th is still sunday in Vienna: last week
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-13 22:00:00', 'UTC'), self::HOUR / 4)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey(), 'week' => '2026-12-14']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.lines.0.logged_seconds', (int) (1.5 * self::HOUR));
        $response->assertJsonPath('data.lines.0.left_seconds', (int) (8.5 * self::HOUR));
    }

    public function test_show_marks_lines_as_tentative_if_the_line_is_tentative_or_the_plan_is_an_estimate(): void
    {
        // Arrange
        $data = $this->employee();
        $firm = $this->approvedProject($data->organization, ['name' => 'A firm']);
        $marked = $this->approvedProject($data->organization, ['name' => 'B marked']);
        $estimate = Project::factory()->forOrganization($data->organization)->create(['name' => 'C estimate', 'plan_status' => PlanStatus::Estimate]);
        ProjectAllocation::factory()->forProject($firm)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 3 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($marked)->forMember($data->member)->tentative()
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 3 * self::HOUR)->create();
        ProjectAllocation::factory()->forProject($estimate)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 3 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert: equal time left, so sorted by project name
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.lines.0.project_name', 'A firm');
        $response->assertJsonPath('data.lines.0.is_tentative', false);
        $response->assertJsonPath('data.lines.1.project_name', 'B marked');
        $response->assertJsonPath('data.lines.1.is_tentative', true);
        $response->assertJsonPath('data.lines.2.project_name', 'C estimate');
        $response->assertJsonPath('data.lines.2.is_tentative', true);
    }

    public function test_show_needs_the_same_number_of_queries_for_many_lines(): void
    {
        // Arrange
        $small = $this->employee();
        $big = $this->employee();
        $createLine = function (object $data): void {
            $project = $this->approvedProject($data->organization, ['client_id' => Client::factory()->forOrganization($data->organization)]);
            ProjectAllocation::factory()->forProject($project)->forMember($data->member)
                ->withWeeks(Carbon::parse('2026-12-14'), 3, 5 * self::HOUR)->create();
            TimeEntry::factory()->forMember($data->member)->forProject($project)
                ->startWithDuration(Carbon::parse('2026-12-15 09:00:00', 'UTC'), self::HOUR)->create();
        };
        $createLine($small);
        for ($i = 0; $i < 8; $i++) {
            $createLine($big);
        }
        foreach ([$small, $big] as $data) {
            MemberLeave::factory()->forMember($data->member)
                ->between(Carbon::parse('2026-12-22'), Carbon::parse('2026-12-22'))
                ->create();
            // Warm up caches of the first request (permissions, membership)
            Passport::actingAs($data->user);
            $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));
        }

        // Act
        Passport::actingAs($small->user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->getJson(route('api.v1.resourcing.me', [$small->organization->getKey()]));
        $smallQueries = count(DB::getQueryLog());
        Passport::actingAs($big->user);
        DB::flushQueryLog();
        $bigResponse = $this->getJson(route('api.v1.resourcing.me', [$big->organization->getKey()]));
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $smallResponse->assertJsonCount(1, 'data.lines');
        $bigResponse->assertJsonCount(8, 'data.lines');
        $this->assertSame($smallQueries, $bigQueries);
    }

    public function test_show_returns_the_capacity_of_the_member_per_week_from_the_capacity_service(): void
    {
        // Arrange
        $data = $this->employee();
        $data->member->employment_type = EmploymentType::Freelance;
        $data->member->available_until = Carbon::parse('2026-12-27');
        $data->member->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.me', [$data->organization->getKey()]));

        // Assert: capacity comes from the capacity service, zero outside the availability window
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.capacity_seconds', 40 * self::HOUR);
        $response->assertJsonPath('data.coming_up.0.capacity_seconds', 40 * self::HOUR);
        $response->assertJsonPath('data.coming_up.1.capacity_seconds', 0);
    }
}
