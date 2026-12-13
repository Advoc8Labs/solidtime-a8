<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\PlanVsActualController;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Service\Resourcing\PlanTrackingService;
use App\Service\Resourcing\PlanVariance;
use App\Service\Resourcing\PlanVsActualService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(PlanVsActualController::class)]
#[UsesClass(PlanVsActualService::class)]
#[UsesClass(PlanVariance::class)]
#[UsesClass(PlanTrackingService::class)]
#[UsesClass(WeekService::class)]
class PlanVsActualEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        // A wednesday: the current week starts on 2026-12-14
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(Organization $organization, array $query = []): string
    {
        return route('api.v1.resourcing.plan-vs-actual', [$organization->getKey(), ...$query]);
    }

    /**
     * A billable project (100.00/h) of a client with one person (cost 50.00/h): the live plan has 5 h per week, the
     * approved baseline 10 h in each of the weeks of 2026-12-07, 12-14 and 12-21. The person tracked $hoursWeek1 in the
     * week of 2026-12-07 and $hoursWeek2 in the current week.
     *
     * @return array{0: Project, 1: Member}
     */
    private function plannedProject(Organization $organization, ?Client $client, int $hoursWeek1, int $hoursWeek2, string $name = 'Website'): array
    {
        $project = Project::factory()->forOrganization($organization)->forClient($client)->create([
            'name' => $name,
            'is_billable' => true,
            'billable_rate' => 10000,
            'plan_status' => PlanStatus::Approved,
            'starts_on' => '2026-12-07',
            'ends_on' => '2026-12-27',
        ]);
        $member = Member::factory()->forOrganization($organization)->create(['cost_rate' => 5000]);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 3, 5 * self::HOUR)->create();
        PlanVersion::factory()->forProject($project)->create(['snapshot' => [[
            'id' => $line->getKey(), 'member_id' => $member->getKey(), 'role_label' => null,
            'is_tentative' => false, 'note' => null, 'sort_order' => 0,
            'weeks' => ['2026-12-07' => 10 * self::HOUR, '2026-12-14' => 10 * self::HOUR, '2026-12-21' => 10 * self::HOUR],
        ]]]);
        if ($hoursWeek1 > 0) {
            TimeEntry::factory()->forMember($member)->forProject($project)
                ->startWithDuration(Carbon::parse('2026-12-08 09:00:00', 'UTC'), $hoursWeek1 * self::HOUR)->create();
        }
        if ($hoursWeek2 > 0) {
            TimeEntry::factory()->forMember($member)->forProject($project)
                ->startWithDuration(Carbon::parse('2026-12-15 09:00:00', 'UTC'), $hoursWeek2 * self::HOUR)->create();
        }

        return [$project, $member];
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function rolesThatCanView(): array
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
        $data = $this->createUserWithPermission(['resourcing:view:all']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $response->assertForbidden();
    }

    public function test_report_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $response->assertForbidden();
    }

    #[DataProvider('rolesThatCanView')]
    public function test_report_compares_the_latest_version_with_tracked_time_and_money(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        // 12 h + 11 h = 23 h against 20 h planned to date: 15% over the plan
        [$project] = $this->plannedProject($data->organization, $client, 12, 11);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.threshold', 10);
        $response->assertJsonPath('data.to', '2026-12-14');
        $response->assertJsonPath('data.from', null);
        $response->assertJsonCount(1, 'data.projects');
        $response->assertJsonPath('data.projects.0.project_id', $project->getKey());
        $response->assertJsonPath('data.projects.0.client_name', 'Acme');
        $response->assertJsonPath('data.projects.0.plan_source', 'baseline');
        $response->assertJsonPath('data.projects.0.version_number', 0);
        $response->assertJsonPath('data.projects.0.planned_total_seconds', 30 * self::HOUR);
        $response->assertJsonPath('data.projects.0.planned_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.projects.0.actual_seconds', 23 * self::HOUR);
        $response->assertJsonPath('data.projects.0.variance_seconds', 3 * self::HOUR);
        $response->assertJsonPath('data.projects.0.variance_percent', 15);
        $response->assertJsonPath('data.projects.0.status', 'over');
        $response->assertJsonPath('data.projects.0.flagged', true);
        $response->assertJsonPath('data.projects.0.money', [
            'planned_billable' => 200000,
            'actual_billable' => 230000,
            'variance_billable' => 30000,
            'planned_cost' => 100000,
            'actual_cost' => 115000,
            'variance_cost' => 15000,
            'planned_margin' => 100000,
            'actual_margin' => 115000,
        ]);
        $response->assertJsonPath('data.clients.0.client_name', 'Acme');
        $response->assertJsonPath('data.clients.0.project_count', 1);
        $response->assertJsonPath('data.clients.0.flagged_project_count', 1);
        $response->assertJsonPath('data.totals.actual_seconds', 23 * self::HOUR);
        $response->assertJsonPath('data.totals.flagged', true);
    }

    public function test_report_compares_with_the_live_plan_on_request(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        // Live plan: 5 h per week, 10 h to date; 11 h tracked is 10% over, exactly at the tolerance
        $this->plannedProject($data->organization, null, 6, 5);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['compare' => 'live']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.projects.0.plan_source', 'live');
        $response->assertJsonPath('data.projects.0.version_number', null);
        $response->assertJsonPath('data.projects.0.planned_seconds', 10 * self::HOUR);
        $response->assertJsonPath('data.projects.0.actual_seconds', 11 * self::HOUR);
        $response->assertJsonPath('data.projects.0.variance_percent', 10);
        $response->assertJsonPath('data.projects.0.status', 'on_track');
        $response->assertJsonPath('data.projects.0.flagged', false);
    }

    public function test_report_uses_the_latest_change_after_approval(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        [$project, $member] = $this->plannedProject($data->organization, null, 10, 0);
        PlanVersion::factory()->forProject($project)->change(1)->create(['snapshot' => [[
            'id' => null, 'member_id' => $member->getKey(), 'role_label' => null,
            'weeks' => ['2026-12-07' => 20 * self::HOUR],
        ]]]);
        Passport::actingAs($data->user);

        // Act
        $latest = $this->getJson($this->url($data->organization));
        $baseline = $this->getJson($this->url($data->organization, ['compare' => 'baseline']));

        // Assert
        $this->assertResponseCode($latest, 200);
        $latest->assertJsonPath('data.projects.0.plan_source', 'version');
        $latest->assertJsonPath('data.projects.0.version_number', 1);
        $latest->assertJsonPath('data.projects.0.planned_seconds', 20 * self::HOUR);
        $latest->assertJsonPath('data.projects.0.variance_percent', -50);
        $latest->assertJsonPath('data.projects.0.status', 'under');
        $baseline->assertJsonPath('data.projects.0.plan_source', 'baseline');
        $baseline->assertJsonPath('data.projects.0.planned_seconds', 20 * self::HOUR);
    }

    public function test_report_window_counts_whole_weeks_between_from_and_to(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->plannedProject($data->organization, null, 12, 9);
        Passport::actingAs($data->user);

        // Act: only the week of 2026-12-14 (any day of it works)
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-12-16', 'to' => '2026-12-20']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.from', '2026-12-14');
        $response->assertJsonPath('data.to', '2026-12-14');
        $response->assertJsonPath('data.projects.0.planned_seconds', 10 * self::HOUR);
        $response->assertJsonPath('data.projects.0.actual_seconds', 9 * self::HOUR);
        $response->assertJsonPath('data.projects.0.variance_percent', -10);
        $response->assertJsonPath('data.projects.0.status', 'on_track');
    }

    public function test_report_rolls_up_by_client_and_sorts_projects_without_client_last(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $acme = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $beta = Client::factory()->forOrganization($data->organization)->create(['name' => 'Beta']);
        $this->plannedProject($data->organization, $beta, 10, 10, 'Beta site');
        $this->plannedProject($data->organization, $acme, 10, 10, 'Acme app');
        $this->plannedProject($data->organization, $acme, 20, 20, 'Acme site');
        $this->plannedProject($data->organization, null, 0, 0, 'Internal');
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(['Acme app', 'Acme site', 'Beta site', 'Internal'], array_column($response->json('data.projects'), 'name'));
        $this->assertSame(['Acme', 'Beta', null], array_column($response->json('data.clients'), 'client_name'));
        $response->assertJsonPath('data.clients.0.project_count', 2);
        $response->assertJsonPath('data.clients.0.flagged_project_count', 1);
        // Acme: 60 h against 40 h is 50% over
        $response->assertJsonPath('data.clients.0.planned_seconds', 40 * self::HOUR);
        $response->assertJsonPath('data.clients.0.actual_seconds', 60 * self::HOUR);
        $response->assertJsonPath('data.clients.0.variance_percent', 50);
        $response->assertJsonPath('data.clients.0.status', 'over');
        $response->assertJsonPath('data.clients.1.status', 'on_track');
        // Nothing tracked against 20 h planned to date
        $response->assertJsonPath('data.clients.2.status', 'under');
        $response->assertJsonPath('data.clients.2.variance_percent', -100);
    }

    public function test_report_filters_by_client_and_hides_projects_without_plan_and_archived_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $acme = Client::factory()->forOrganization($data->organization)->create();
        $beta = Client::factory()->forOrganization($data->organization)->create();
        [$acmeProject] = $this->plannedProject($data->organization, $acme, 1, 1);
        $this->plannedProject($data->organization, $beta, 1, 1);
        [$archived] = $this->plannedProject($data->organization, $acme, 1, 1);
        $archived->archived_at = Carbon::now();
        $archived->save();
        $noPlan = Project::factory()->forOrganization($data->organization)->forClient($acme)->create();
        $member = Member::factory()->forOrganization($data->organization)->create();
        TimeEntry::factory()->forMember($member)->forProject($noPlan)
            ->startWithDuration(Carbon::parse('2026-12-15 09:00:00', 'UTC'), 2 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $filtered = $this->getJson($this->url($data->organization, ['client_ids' => [$acme->getKey()]]));
        $everything = $this->getJson($this->url($data->organization, [
            'client_ids' => [$acme->getKey()],
            'include_archived' => 'true',
            'include_without_plan' => 'true',
        ]));

        // Assert
        $this->assertResponseCode($filtered, 200);
        $this->assertSame([$acmeProject->getKey()], array_column($filtered->json('data.projects'), 'project_id'));
        $this->assertCount(3, $everything->json('data.projects'));
        $unplanned = collect($everything->json('data.projects'))->firstWhere('project_id', $noPlan->getKey());
        $this->assertSame('unplanned', $unplanned['status']);
        $this->assertTrue($unplanned['flagged']);
        $this->assertNull($unplanned['variance_percent']);
    }

    public function test_report_uses_the_organization_threshold(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $data->organization->plan_variance_threshold = 20;
        $data->organization->save();
        $this->plannedProject($data->organization, null, 12, 11);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert: 15% over is within ±20%
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.threshold', 20);
        $response->assertJsonPath('data.projects.0.status', 'on_track');
        $response->assertJsonPath('data.projects.0.flagged', false);
    }

    public function test_report_hides_money_without_the_view_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['plan-vs-actual:view']);
        $this->plannedProject($data->organization, null, 1, 1);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonMissingPath('data.projects.0.money');
        $response->assertJsonMissingPath('data.clients.0.money');
        $response->assertJsonMissingPath('data.totals.money');
    }

    public function test_report_does_not_show_projects_of_other_organizations(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $other = Organization::factory()->create();
        $this->plannedProject($other, null, 1, 1);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization));
        $foreignClient = $this->getJson($this->url($data->organization, ['client_ids' => [Client::factory()->forOrganization($other)->create()->getKey()]]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(0, 'data.projects');
        $response->assertJsonPath('data.totals.status', 'no_activity');
        $foreignClient->assertStatus(422);
    }

    public function test_report_validates_the_window(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson($this->url($data->organization, ['from' => '2026-12-20', 'to' => '2026-12-01']));

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['to']);
    }

    public function test_report_query_count_does_not_depend_on_the_number_of_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $this->plannedProject($data->organization, Client::factory()->forOrganization($data->organization)->create(), 1, 1);
        Passport::actingAs($data->user);
        $this->getJson($this->url($data->organization));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->url($data->organization));
        $fewQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        for ($i = 0; $i < 4; $i++) {
            $this->plannedProject($data->organization, Client::factory()->forOrganization($data->organization)->create(), 1, 1, 'Project '.$i);
        }

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($this->url($data->organization));
        $manyQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(5, 'data.projects');
        $this->assertSame($fewQueries, $manyQueries);
    }
}
