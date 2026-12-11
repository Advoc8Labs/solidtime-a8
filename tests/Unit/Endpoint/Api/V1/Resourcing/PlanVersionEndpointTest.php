<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\ClientSignoff;
use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\PlanController;
use App\Http\Controllers\Api\V1\Resourcing\PlanVersionController;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\LoadService;
use App\Service\Resourcing\PlanVersionService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(PlanVersionController::class)]
#[UsesClass(PlanController::class)]
#[UsesClass(PlanVersionService::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(LoadService::class)]
#[UsesClass(WeekService::class)]
class PlanVersionEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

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

    /**
     * @return array<string, array{Role}>
     */
    public static function planningRoles(): array
    {
        return [
            'owner' => [Role::Owner],
            'admin' => [Role::Admin],
            'manager' => [Role::Manager],
        ];
    }

    private function project(Organization $organization, PlanStatus $status = PlanStatus::Estimate): Project
    {
        return Project::factory()->forOrganization($organization)->billable(10000)->create([
            'starts_on' => '2026-12-07',
            'ends_on' => '2026-12-27',
            'plan_status' => $status,
        ]);
    }

    private function line(Project $project, ?Member $member = null, int $weeks = 2, int $secondsPerWeek = 10 * self::HOUR): ProjectAllocation
    {
        $member ??= Member::factory()->forOrganization($project->organization)->create(['cost_rate' => 5000]);

        return ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), $weeks, $secondsPerWeek)->create();
    }

    private function approve(Project $project, Member $by): PlanVersion
    {
        return app(PlanVersionService::class)->approve($project, $by);
    }

    private function setWeek(ProjectAllocation $line, string $weekStart, int $seconds): void
    {
        app(AllocationService::class)->upsertCells($line->project, [[
            'allocation_id' => $line->getKey(),
            'week_start' => $weekStart,
            'seconds' => $seconds,
        ]]);
    }

    // Approve

    #[DataProvider('planningRoles')]
    public function test_approve_saves_the_baseline_for_planning_roles(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $project = $this->project($data->organization);
        $this->line($project);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.number', 0);
        $response->assertJsonPath('data.kind', 'baseline');
        $response->assertJsonPath('data.reason', null);
        $response->assertJsonPath('data.client_signoff', 'not_needed');
        $response->assertJsonPath('data.total_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.total_billable', 200000);
        $response->assertJsonPath('data.total_cost', 100000);
        $response->assertJsonPath('data.created_by_member_id', $data->member->getKey());
        $response->assertJsonPath('data.created_by_name', $data->user->name);
        $response->assertJsonPath('project.plan_status', 'approved');
        $project->refresh();
        $this->assertSame(PlanStatus::Approved, $project->plan_status);
        $this->assertNotNull($project->approved_at);
    }

    public function test_approve_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, PlanVersion::query()->count());
    }

    public function test_approve_fails_with_only_the_plan_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'resourcing:plan']);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_approve_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $otherProject->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertSame(PlanStatus::Estimate, $otherProject->refresh()->plan_status);
    }

    public function test_approve_fails_if_the_plan_is_already_approved(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $this->approve($project, $data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan_status']);
        $this->assertSame(1, PlanVersion::query()->count());
    }

    public function test_approve_hides_money_fields_without_the_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all', 'resourcing:approve']);
        $project = $this->project($data->organization);
        $this->line($project);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonMissingPath('data.total_billable');
        $response->assertJsonMissingPath('data.total_cost');
        $this->assertSame(200000, PlanVersion::query()->firstOrFail()->total_billable);
    }

    public function test_plan_status_can_not_go_back_to_estimate_after_approval(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);
        $this->postJson(route('api.v1.resourcing.plan.approve', [$data->organization->getKey(), $project->getKey()]))->assertCreated();

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan.update', [$data->organization->getKey(), $project->getKey()]), [
            'plan_status' => 'estimate',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan_status']);
        $this->assertSame(PlanStatus::Approved, $project->refresh()->plan_status);
    }

    // Save change

    #[DataProvider('planningRoles')]
    public function test_store_saves_the_unsaved_changes_as_the_next_change(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 4 * self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]), [
            'reason' => 'Client added a cut-down',
            'client_signoff' => 'pending',
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.number', 1);
        $response->assertJsonPath('data.kind', 'change');
        $response->assertJsonPath('data.reason', 'Client added a cut-down');
        $response->assertJsonPath('data.client_signoff', 'pending');
        $response->assertJsonPath('data.total_seconds', 24 * self::HOUR);
        $this->assertSame(2, PlanVersion::query()->whereBelongsTo($project, 'project')->count());
    }

    public function test_store_defaults_the_client_signoff_to_not_needed(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 4 * self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]), [
            'reason' => 'Internal change',
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.client_signoff', 'not_needed');
    }

    public function test_store_fails_without_a_reason_or_with_an_invalid_signoff(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 4 * self::HOUR);
        Passport::actingAs($data->user);
        $url = route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]);

        // Act
        $withoutReason = $this->postJson($url, ['client_signoff' => 'pending']);
        $tooLong = $this->postJson($url, ['reason' => str_repeat('a', 2001)]);
        $badSignoff = $this->postJson($url, ['reason' => 'Ok', 'client_signoff' => 'maybe']);

        // Assert
        $withoutReason->assertUnprocessable();
        $withoutReason->assertJsonValidationErrors(['reason']);
        $tooLong->assertUnprocessable();
        $tooLong->assertJsonValidationErrors(['reason']);
        $badSignoff->assertUnprocessable();
        $badSignoff->assertJsonValidationErrors(['client_signoff']);
        $this->assertSame(1, PlanVersion::query()->count());
    }

    public function test_store_fails_without_unsaved_changes(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $this->line($project);
        $this->approve($project, $data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]), [
            'reason' => 'Nothing',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan']);
    }

    public function test_store_fails_if_the_plan_is_not_approved(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $this->line($project);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]), [
            'reason' => 'Too early',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan_status']);
        $this->assertSame(0, PlanVersion::query()->count());
    }

    public function test_store_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $project->getKey()]), [
            'reason' => 'Nope',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_store_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan-versions.store', [$data->organization->getKey(), $otherProject->getKey()]), [
            'reason' => 'Nope',
        ]);

        // Assert
        $response->assertForbidden();
    }

    // List

    public function test_index_lists_versions_newest_first(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 4 * self::HOUR);
        app(PlanVersionService::class)->saveChange($project, $data->member, 'More', ClientSignoff::Pending);
        PlanVersion::factory()->forProject($this->project($data->organization))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.index', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.number', 1);
        $response->assertJsonPath('data.0.reason', 'More');
        $response->assertJsonPath('data.0.created_by_name', $data->user->name);
        $response->assertJsonPath('data.0.total_cost', 120000);
        $response->assertJsonPath('data.1.number', 0);
        $response->assertJsonMissingPath('data.0.snapshot');
    }

    public function test_index_hides_money_fields_without_the_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all']);
        $project = $this->project($data->organization);
        $this->line($project);
        $this->approve($project, $data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.index', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.total_seconds', 20 * self::HOUR);
        $response->assertJsonMissingPath('data.0.total_billable');
        $response->assertJsonMissingPath('data.0.total_cost');
    }

    public function test_index_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.index', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.index', [$data->organization->getKey(), $otherProject->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Show

    public function test_show_returns_the_baseline_with_its_diff_against_an_empty_plan(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $version = $this->approve($project, $data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $version->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.number', 0);
        $response->assertJsonPath('data.previous_version', null);
        $response->assertJsonPath('data.compared_to', 'previous');
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.id', $line->getKey());
        $response->assertJsonPath('data.lines.0.member_name', $line->member?->user->name);
        $response->assertJsonPath('data.lines.0.total_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.lines.0.weeks', ['2026-12-07' => 10 * self::HOUR, '2026-12-14' => 10 * self::HOUR]);
        $response->assertJsonPath('data.diff.change_count', 1);
        $response->assertJsonPath('data.diff.added_count', 1);
        $response->assertJsonPath('data.diff.total_seconds_delta', 20 * self::HOUR);
        $response->assertJsonPath('data.diff.lines.0.change', 'added');
    }

    public function test_show_returns_a_change_with_its_diff_against_the_previous_version(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $removed = $this->line($project);
        $baseline = $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-07', 6 * self::HOUR);
        $this->setWeek($line, '2026-12-21', 2 * self::HOUR);
        $removed->delete();
        $change = app(PlanVersionService::class)->saveChange($project, $data->member, 'Smaller', ClientSignoff::Pending);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $change->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.previous_version.id', $baseline->getKey());
        $response->assertJsonPath('data.previous_version.number', 0);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.diff.change_count', 2);
        $response->assertJsonPath('data.diff.changed_count', 1);
        $response->assertJsonPath('data.diff.removed_count', 1);
        $response->assertJsonPath('data.diff.total_seconds_delta', -2 * self::HOUR - 20 * self::HOUR);
        $response->assertJsonPath('data.diff.lines.0.id', $line->getKey());
        $response->assertJsonPath('data.diff.lines.0.change', 'changed');
        $response->assertJsonPath('data.diff.lines.0.changed_fields', ['weeks']);
        $response->assertJsonPath('data.diff.lines.0.weeks', ['2026-12-07' => -4 * self::HOUR, '2026-12-21' => 2 * self::HOUR]);
        $response->assertJsonPath('data.diff.lines.1.id', $removed->getKey());
        $response->assertJsonPath('data.diff.lines.1.change', 'removed');
        $response->assertJsonPath('data.diff.lines.1.after', null);
    }

    public function test_show_can_compare_the_version_to_the_live_plan(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $version = $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 3 * self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [
            $data->organization->getKey(),
            $project->getKey(),
            $version->getKey(),
            'compare' => 'live',
        ]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.compared_to', 'live');
        $response->assertJsonPath('data.diff.change_count', 1);
        $response->assertJsonPath('data.diff.lines.0.weeks', ['2026-12-21' => 3 * self::HOUR]);
    }

    public function test_show_hides_money_fields_without_the_costs_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['resourcing:view:all']);
        $project = $this->project($data->organization);
        $this->line($project);
        $version = $this->approve($project, $data->member);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $version->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonMissingPath('data.total_billable');
        $response->assertJsonMissingPath('data.total_cost');
    }

    public function test_show_fails_for_a_version_of_another_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $otherVersion = PlanVersion::factory()->forProject($this->project($data->organization))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $otherVersion->getKey()]));

        // Assert
        $response->assertNotFound();
    }

    public function test_show_fails_for_a_version_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $otherVersion = PlanVersion::factory()->forProject($this->project(Organization::factory()->create()))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $otherVersion->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        $version = PlanVersion::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan-versions.show', [$data->organization->getKey(), $project->getKey(), $version->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Update

    public function test_update_changes_only_the_client_signoff(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $version = PlanVersion::factory()->forProject($project)->change(1, 'Original reason')->create([
            'client_signoff' => ClientSignoff::Pending,
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan-versions.update', [$data->organization->getKey(), $version->getKey()]), [
            'client_signoff' => 'approved',
            'reason' => 'Changed reason',
            'number' => 7,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.client_signoff', 'approved');
        $response->assertJsonPath('data.reason', 'Original reason');
        $version->refresh();
        $this->assertSame(ClientSignoff::Approved, $version->client_signoff);
        $this->assertSame('Original reason', $version->reason);
        $this->assertSame(1, $version->number);
    }

    public function test_update_fails_without_a_valid_signoff(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $version = PlanVersion::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $missing = $this->putJson(route('api.v1.resourcing.plan-versions.update', [$data->organization->getKey(), $version->getKey()]), []);
        $invalid = $this->putJson(route('api.v1.resourcing.plan-versions.update', [$data->organization->getKey(), $version->getKey()]), [
            'client_signoff' => 'signed',
        ]);

        // Assert
        $missing->assertUnprocessable();
        $missing->assertJsonValidationErrors(['client_signoff']);
        $invalid->assertUnprocessable();
        $invalid->assertJsonValidationErrors(['client_signoff']);
    }

    public function test_update_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        $version = PlanVersion::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan-versions.update', [$data->organization->getKey(), $version->getKey()]), [
            'client_signoff' => 'approved',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(ClientSignoff::NotNeeded, $version->refresh()->client_signoff);
    }

    public function test_update_fails_for_a_version_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherVersion = PlanVersion::factory()->forProject($this->project(Organization::factory()->create()))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.plan-versions.update', [$data->organization->getKey(), $otherVersion->getKey()]), [
            'client_signoff' => 'approved',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(ClientSignoff::NotNeeded, $otherVersion->refresh()->client_signoff);
    }

    // Revert

    #[DataProvider('planningRoles')]
    public function test_revert_discards_unsaved_changes(Role $role): void
    {
        // Arrange
        $data = $this->createUserWithRole($role);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $version = $this->approve($project, $data->member);
        $this->setWeek($line, '2026-12-21', 5 * self::HOUR);
        $line->delete();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.revert', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $line->getKey());
        $response->assertJsonPath('data.0.total_seconds', 20 * self::HOUR);
        $response->assertJsonPath('version.id', $version->getKey());
        $this->assertSame(20 * self::HOUR, (int) AllocationWeek::query()->where('allocation_id', '=', $line->getKey())->sum('seconds'));
    }

    public function test_revert_fails_without_a_saved_version(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.revert', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['plan']);
    }

    public function test_revert_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.revert', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_revert_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->project(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.plan.revert', [$data->organization->getKey(), $otherProject->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Plan: latest version and unsaved changes

    public function test_plan_has_no_unsaved_change_count_before_approval(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $this->line($project);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.latest_version', null);
        $response->assertJsonPath('data.unsaved_change_count', null);
    }

    public function test_plan_counts_unsaved_changes_since_the_latest_version(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->project($data->organization);
        $line = $this->line($project);
        $removed = $this->line($project);
        $version = $this->approve($project, $data->member);
        Passport::actingAs($data->user);
        $url = route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]);

        // Act
        $unchanged = $this->getJson($url);
        $this->setWeek($line, '2026-12-21', 5 * self::HOUR);
        $removed->delete();
        $this->line($project);
        $changed = $this->getJson($url);

        // Assert
        $this->assertResponseCode($unchanged, 200);
        $unchanged->assertJsonPath('data.unsaved_change_count', 0);
        $unchanged->assertJsonPath('data.latest_version.id', $version->getKey());
        $unchanged->assertJsonPath('data.latest_version.number', 0);
        $unchanged->assertJsonPath('data.latest_version.created_by_name', $data->user->name);
        $this->assertResponseCode($changed, 200);
        $changed->assertJsonPath('data.unsaved_change_count', 3);
    }

    public function test_plan_counts_unsaved_changes_of_the_whole_plan_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create([
            'starts_on' => '2026-12-07',
            'ends_on' => '2026-12-27',
        ]);
        $this->line($project, $data->member);
        $other = $this->line($project);
        $this->approve($project, $data->ownerMember);
        $this->setWeek($other, '2026-12-21', 5 * self::HOUR);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.unsaved_change_count', 1);
        $response->assertJsonMissingPath('data.latest_version.total_cost');
    }

    public function test_plan_needs_the_same_number_of_queries_for_many_lines_with_a_version(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $smallProject = $this->project($data->organization);
        $bigProject = $this->project($data->organization);
        $this->line($smallProject);
        for ($i = 0; $i < 8; $i++) {
            $this->line($bigProject);
        }
        $this->approve($smallProject, $data->member);
        $this->approve($bigProject, $data->member);
        $this->line($bigProject);
        Passport::actingAs($data->user);
        // Warm up caches of the first request (permissions, membership)
        $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $smallProject->getKey()]));

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $smallResponse = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $smallProject->getKey()]));
        $smallQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $bigResponse = $this->getJson(route('api.v1.resourcing.plan.show', [$data->organization->getKey(), $bigProject->getKey()]));
        $bigQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertResponseCode($smallResponse, 200);
        $this->assertResponseCode($bigResponse, 200);
        $smallResponse->assertJsonPath('data.unsaved_change_count', 0);
        $bigResponse->assertJsonPath('data.unsaved_change_count', 1);
        $this->assertSame($smallQueries, $bigQueries);
    }
}
