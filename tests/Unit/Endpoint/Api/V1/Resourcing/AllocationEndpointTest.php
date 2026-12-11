<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\PlanStatus;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\Resourcing\AllocationController;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\User;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(AllocationController::class)]
#[UsesClass(AllocationService::class)]
#[UsesClass(WeekService::class)]
class AllocationEndpointTest extends ApiEndpointTestAbstract
{
    private const int HOUR = 3600;

    private function projectWithWindow(Organization $organization, string $startsOn = '2026-12-07', string $endsOn = '2026-12-27'): Project
    {
        return Project::factory()->forOrganization($organization)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'plan_status' => PlanStatus::Approved,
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

    // ----- store -----

    public function test_store_adds_a_person_line_and_makes_the_person_a_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $member->getKey(),
            'note' => 'Edit days',
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.member_id', $member->getKey());
        $response->assertJsonPath('data.member_name', $member->user->name);
        $response->assertJsonPath('data.note', 'Edit days');
        $response->assertJsonPath('data.total_seconds', 0);
        $response->assertJsonPath('data.weeks', []);
        $this->assertDatabaseHas(ProjectAllocation::class, ['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $projectMember = ProjectMember::query()->where('project_id', $project->getKey())->where('member_id', $member->getKey())->first();
        $this->assertNotNull($projectMember);
        $this->assertSame($member->user_id, $projectMember->user_id);
        $this->assertNull($projectMember->billable_rate);
    }

    public function test_store_keeps_an_existing_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $projectMember = ProjectMember::factory()->forProject($project)->forMember($member)->create(['billable_rate' => 9000]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $this->assertSame(1, ProjectMember::query()->where('project_id', $project->getKey())->count());
        $this->assertSame(9000, $projectMember->refresh()->billable_rate);
    }

    public function test_store_does_not_make_a_placeholder_a_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $placeholder = Member::factory()->forOrganization($data->organization)
            ->forUser(User::factory()->placeholder()->create())
            ->role(Role::Placeholder)
            ->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $placeholder->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.member_is_placeholder', true);
        $this->assertSame(0, ProjectMember::query()->where('project_id', $project->getKey())->count());
    }

    public function test_store_spreads_the_total_over_the_project_window_with_the_exact_total(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'role_label' => 'Designer',
            'total_seconds' => 10 * self::HOUR,
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.member_id', null);
        $response->assertJsonPath('data.role_label', 'Designer');
        $response->assertJsonPath('data.total_seconds', 10 * self::HOUR);
        $response->assertJsonPath('data.weeks', [
            ['week_start' => '2026-12-07', 'seconds' => 12000],
            ['week_start' => '2026-12-14', 'seconds' => 12000],
            ['week_start' => '2026-12-21', 'seconds' => 12000],
        ]);
    }

    public function test_store_spreads_the_total_over_the_given_range(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = Project::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'role_label' => 'Editor',
            'is_tentative' => true,
            'total_seconds' => 7 * self::HOUR + 30,
            'starts_on' => '2027-01-06',
            'ends_on' => '2027-01-12',
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.is_tentative', true);
        $response->assertJsonPath('data.counts_as_tentative', true);
        $response->assertJsonPath('data.weeks', [
            ['week_start' => '2027-01-04', 'seconds' => 12600],
            ['week_start' => '2027-01-11', 'seconds' => 12630],
        ]);
    }

    public function test_store_with_a_total_fails_without_a_range_or_project_window(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = Project::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'role_label' => 'Editor',
            'total_seconds' => 7 * self::HOUR,
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['total_seconds']);
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_store_fails_with_422_if_the_person_already_has_a_line(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['member_id']);
        $this->assertSame(1, ProjectAllocation::query()->where('project_id', $project->getKey())->count());
    }

    public function test_store_allows_many_role_lines(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')->create(['sort_order' => 4]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'role_label' => 'Designer',
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
        $response->assertJsonPath('data.sort_order', 5);
    }

    public function test_store_fails_without_member_and_role(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'note' => 'Nobody',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['member_id', 'role_label']);
    }

    public function test_store_fails_for_a_member_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $otherMember = Member::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $otherMember->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['member_id']);
    }

    public function test_store_fails_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $project->getKey()]), [
            'member_id' => $data->member->getKey(),
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_store_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherProject = $this->projectWithWindow(Organization::factory()->create());
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.store', [$data->organization->getKey(), $otherProject->getKey()]), [
            'role_label' => 'Designer',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, ProjectAllocation::query()->count());
    }

    public function test_store_response_has_money_fields_only_with_the_costs_permission(): void
    {
        // Arrange
        $withCosts = $this->createUserWithPermission(['resourcing:plan', 'resourcing:view-costs']);
        $withoutCosts = $this->createUserWithPermission(['resourcing:plan']);
        $projectWithCosts = Project::factory()->forOrganization($withCosts->organization)->billable(10000)->create();
        $projectWithoutCosts = Project::factory()->forOrganization($withoutCosts->organization)->billable(10000)->create();
        $memberWithCosts = Member::factory()->forOrganization($withCosts->organization)->create(['cost_rate' => 6000]);
        $memberWithoutCosts = Member::factory()->forOrganization($withoutCosts->organization)->create(['cost_rate' => 6000]);

        // Act
        Passport::actingAs($withCosts->user);
        $responseWithCosts = $this->postJson(route('api.v1.resourcing.allocations.store', [$withCosts->organization->getKey(), $projectWithCosts->getKey()]), [
            'member_id' => $memberWithCosts->getKey(),
            'total_seconds' => 2 * self::HOUR,
            'starts_on' => '2026-12-07',
            'ends_on' => '2026-12-07',
        ]);
        Passport::actingAs($withoutCosts->user);
        $responseWithoutCosts = $this->postJson(route('api.v1.resourcing.allocations.store', [$withoutCosts->organization->getKey(), $projectWithoutCosts->getKey()]), [
            'member_id' => $memberWithoutCosts->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($responseWithCosts, 201);
        $responseWithCosts->assertJsonPath('data.bill_rate', 10000);
        $responseWithCosts->assertJsonPath('data.cost_rate', 6000);
        $responseWithCosts->assertJsonPath('data.total_billable', 20000);
        $responseWithCosts->assertJsonPath('data.total_cost', 12000);
        $this->assertResponseCode($responseWithoutCosts, 201);
        $responseWithoutCosts->assertJsonMissingPath('data.bill_rate');
        $responseWithoutCosts->assertJsonMissingPath('data.cost_rate');
        $responseWithoutCosts->assertJsonMissingPath('data.total_billable');
        $responseWithoutCosts->assertJsonMissingPath('data.total_cost');
    }

    // ----- update -----

    public function test_update_assigns_a_role_line_to_a_person_and_makes_them_a_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->roleOnly('Designer')
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 4 * self::HOUR)->create();
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $line->getKey()]), [
            'member_id' => $member->getKey(),
            'is_tentative' => true,
            'note' => 'Booked',
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.member_id', $member->getKey());
        $response->assertJsonPath('data.role_label', 'Designer');
        $response->assertJsonPath('data.is_tentative', true);
        $response->assertJsonPath('data.note', 'Booked');
        $response->assertJsonPath('data.total_seconds', 8 * self::HOUR);
        $this->assertTrue(ProjectMember::query()->where('project_id', $project->getKey())->where('member_id', $member->getKey())->exists());
    }

    public function test_update_fails_with_422_if_the_person_already_has_a_line(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
        $roleLine = ProjectAllocation::factory()->forProject($project)->roleOnly()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $roleLine->getKey()]), [
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['member_id']);
        $this->assertNull($roleLine->refresh()->member_id);
    }

    public function test_update_can_not_remove_the_role_of_a_role_line(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $roleLine = ProjectAllocation::factory()->forProject($project)->roleOnly()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $roleLine->getKey()]), [
            'role_label' => null,
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['role_label']);
    }

    public function test_update_total_spreads_over_the_planned_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 4 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $line->getKey()]), [
            'total_seconds' => 5 * self::HOUR,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.total_seconds', 5 * self::HOUR);
        $this->assertSame(['2026-12-14' => 9000, '2026-12-21' => 9000], $this->weeksOf($line));
    }

    public function test_update_total_without_planned_weeks_uses_the_project_window(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $line->getKey()]), [
            'total_seconds' => 3 * self::HOUR,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(['2026-12-07' => 3600, '2026-12-14' => 3600, '2026-12-21' => 3600], $this->weeksOf($line));
    }

    public function test_update_fails_for_a_line_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $otherLine = ProjectAllocation::factory()->forProject($this->projectWithWindow(Organization::factory()->create()))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $otherLine->getKey()]), [
            'note' => 'Hijacked',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertNull($otherLine->refresh()->note);
    }

    public function test_update_fails_for_employee_even_on_their_own_line(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing.allocations.update', [$data->organization->getKey(), $line->getKey()]), [
            'note' => 'Mine',
        ]);

        // Assert
        $response->assertForbidden();
    }

    // ----- destroy -----

    public function test_destroy_removes_the_line_and_its_weeks_but_keeps_the_project_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        ProjectMember::factory()->forProject($project)->forMember($member)->create();
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing.allocations.destroy', [$data->organization->getKey(), $line->getKey()]));

        // Assert
        $this->assertResponseCode($response, 204);
        $this->assertDatabaseMissing(ProjectAllocation::class, ['id' => $line->getKey()]);
        $this->assertSame(0, AllocationWeek::query()->count());
        $this->assertTrue(ProjectMember::query()->where('project_id', $project->getKey())->where('member_id', $member->getKey())->exists());
    }

    public function test_destroy_fails_for_a_line_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $otherLine = ProjectAllocation::factory()->forProject($this->projectWithWindow(Organization::factory()->create()))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing.allocations.destroy', [$data->organization->getKey(), $otherLine->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(ProjectAllocation::class, ['id' => $otherLine->getKey()]);
    }

    // ----- actions -----

    public function test_shift_moves_the_weeks_and_keeps_the_total(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 3, 5 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.shift', [$data->organization->getKey(), $line->getKey()]), [
            'weeks' => -1,
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.total_seconds', 15 * self::HOUR);
        $this->assertSame([
            '2026-11-30' => 5 * self::HOUR,
            '2026-12-07' => 5 * self::HOUR,
            '2026-12-14' => 5 * self::HOUR,
        ], $this->weeksOf($line));
    }

    public function test_stretch_spreads_the_total_to_the_new_end(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 6 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.stretch', [$data->organization->getKey(), $line->getKey()]), [
            'ends_on' => '2026-12-27',
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.total_seconds', 12 * self::HOUR);
        $this->assertSame([
            '2026-12-07' => 4 * self::HOUR,
            '2026-12-14' => 4 * self::HOUR,
            '2026-12-21' => 4 * self::HOUR,
        ], $this->weeksOf($line));
    }

    public function test_stretch_fails_if_the_end_is_before_the_start(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 6 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.stretch', [$data->organization->getKey(), $line->getKey()]), [
            'ends_on' => '2026-12-01',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['ends_on']);
        $this->assertCount(2, $this->weeksOf($line));
    }

    public function test_spread_evens_out_the_line_from_its_first_to_its_last_week(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->create();
        AllocationWeek::factory()->create(['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => 8 * self::HOUR]);
        AllocationWeek::factory()->create(['allocation_id' => $line->getKey(), 'week_start' => '2026-12-21', 'seconds' => self::HOUR]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.spread', [$data->organization->getKey(), $line->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.total_seconds', 9 * self::HOUR);
        $this->assertSame([
            '2026-12-07' => 3 * self::HOUR,
            '2026-12-14' => 3 * self::HOUR,
            '2026-12-21' => 3 * self::HOUR,
        ], $this->weeksOf($line));
    }

    public function test_split_to_a_role_adds_up_to_the_original_total(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->tentative()->create();
        AllocationWeek::factory()->create(['allocation_id' => $line->getKey(), 'week_start' => '2026-12-07', 'seconds' => 10 * self::HOUR]);
        AllocationWeek::factory()->create(['allocation_id' => $line->getKey(), 'week_start' => '2026-12-14', 'seconds' => 7 * self::HOUR + 7]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.split', [$data->organization->getKey(), $line->getKey()]), [
            'percent' => 30,
            'role_label' => 'Junior editor',
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(2, 'data');
        $newLine = ProjectAllocation::query()->where('project_id', $project->getKey())->whereKeyNot($line->getKey())->firstOrFail();
        $this->assertSame('Junior editor', $newLine->role_label);
        $this->assertTrue($newLine->is_tentative);
        $source = $this->weeksOf($line);
        $target = $this->weeksOf($newLine);
        // 30% of 10h is 3h; 30% of 7h 0m 7s is 2h 6m 2.1s, rounded down to 2h 6m
        $this->assertSame(['2026-12-07' => 3 * self::HOUR, '2026-12-14' => 7560], $target);
        $this->assertSame(['2026-12-07' => 7 * self::HOUR, '2026-12-14' => 7 * self::HOUR + 7 - 7560], $source);
        $this->assertSame(17 * self::HOUR + 7, array_sum($source) + array_sum($target));
    }

    public function test_split_to_a_person_with_a_line_adds_the_time_to_their_line(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 10 * self::HOUR)->create();
        $memberLine = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 2 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.split', [$data->organization->getKey(), $line->getKey()]), [
            'percent' => 50,
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $this->assertSame(2, ProjectAllocation::query()->where('project_id', $project->getKey())->count());
        $this->assertSame(['2026-12-07' => 5 * self::HOUR, '2026-12-14' => 5 * self::HOUR], $this->weeksOf($line));
        $this->assertSame(['2026-12-07' => 5 * self::HOUR, '2026-12-14' => 7 * self::HOUR], $this->weeksOf($memberLine));
    }

    public function test_split_to_a_new_person_creates_their_line_and_project_membership(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $line = ProjectAllocation::factory()->forProject($project)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 4 * self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.split', [$data->organization->getKey(), $line->getKey()]), [
            'percent' => 25,
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.1.member_id', $member->getKey());
        $response->assertJsonPath('data.1.total_seconds', self::HOUR);
        $response->assertJsonPath('data.0.total_seconds', 3 * self::HOUR);
        $this->assertTrue(ProjectMember::query()->where('project_id', $project->getKey())->where('member_id', $member->getKey())->exists());
    }

    public function test_split_fails_to_the_same_person(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = $this->projectWithWindow($data->organization);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing.allocations.split', [$data->organization->getKey(), $line->getKey()]), [
            'percent' => 25,
            'member_id' => $member->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['member_id']);
    }

    public function test_actions_fail_for_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->projectWithWindow($data->organization);
        $line = ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, self::HOUR)->create();
        Passport::actingAs($data->user);

        // Act
        $shift = $this->postJson(route('api.v1.resourcing.allocations.shift', [$data->organization->getKey(), $line->getKey()]), ['weeks' => 1]);
        $spread = $this->postJson(route('api.v1.resourcing.allocations.spread', [$data->organization->getKey(), $line->getKey()]));
        $delete = $this->deleteJson(route('api.v1.resourcing.allocations.destroy', [$data->organization->getKey(), $line->getKey()]));

        // Assert
        $shift->assertForbidden();
        $spread->assertForbidden();
        $delete->assertForbidden();
        $this->assertSame(['2026-12-07' => self::HOUR], $this->weeksOf($line));
    }
}
