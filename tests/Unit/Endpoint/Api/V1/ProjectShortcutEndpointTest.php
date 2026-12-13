<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ProjectShortcutController;
use App\Models\Organization;
use App\Models\PinnedProject;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Service\ProjectShortcutService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ProjectShortcutController::class)]
#[UsesClass(ProjectShortcutService::class)]
class ProjectShortcutEndpointTest extends ApiEndpointTestAbstract
{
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

    public function test_index_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_fails_for_an_organization_the_user_is_not_a_member_of(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherOrganization = Organization::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$otherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_returns_own_pins_in_pin_order_and_recent_projects_most_recent_first(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $first = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $second = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        PinnedProject::factory()->forMember($data->member)->forProject($second)->create(['created_at' => Carbon::now()->subDay()]);
        PinnedProject::factory()->forMember($data->member)->forProject($first)->create(['created_at' => Carbon::now()]);
        // A pin of someone else is not returned
        PinnedProject::factory()->forMember($data->ownerMember)->forProject(
            Project::factory()->forOrganization($data->organization)->isPublic()->create()
        )->create();

        $older = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $newer = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $tooOld = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        TimeEntry::factory()->forMember($data->member)->forProject($older)->startWithDuration(Carbon::now()->subDays(3), 3600)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($newer)->startWithDuration(Carbon::now()->subDay(), 3600)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($older)->startWithDuration(Carbon::now()->subDays(2), 3600)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($tooOld)->startWithDuration(Carbon::now()->subDays(40), 3600)->create();
        // Time of someone else does not count
        TimeEntry::factory()->forMember($data->ownerMember)->forProject($tooOld)->startWithDuration(Carbon::now()->subHour(), 600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertExactJson([
            'data' => [
                'pinned_project_ids' => [$second->getKey(), $first->getKey()],
                'recent_project_ids' => [$newer->getKey(), $older->getKey()],
            ],
        ]);
    }

    public function test_index_leaves_out_archived_projects_and_projects_the_employee_can_no_longer_see(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $archived = Project::factory()->forOrganization($data->organization)->isPublic()->archived()->create();
        $hidden = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        $ownPrivate = Project::factory()->forOrganization($data->organization)->isPrivate()->addMember($data->member)->create();
        foreach ([$archived, $hidden, $ownPrivate] as $project) {
            PinnedProject::factory()->forMember($data->member)->forProject($project)->create();
            TimeEntry::factory()->forMember($data->member)->forProject($project)->startWithDuration(Carbon::now()->subDay(), 600)->create();
        }
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.pinned_project_ids', [$ownPrivate->getKey()]);
        $response->assertJsonPath('data.recent_project_ids', [$ownPrivate->getKey()]);
    }

    public function test_index_returns_at_most_five_recent_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        for ($i = 0; $i < 7; $i++) {
            $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
            TimeEntry::factory()->forMember($data->member)->forProject($project)->startWithDuration(Carbon::now()->subHours($i + 1), 600)->create();
        }
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(ProjectShortcutService::RECENT_LIMIT, 'data.recent_project_ids');
    }

    public function test_pin_adds_the_project_once(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        Passport::actingAs($data->user);

        // Act
        $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);
        $response = $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.pinned_project_ids', [$project->getKey()]);
        $this->assertSame(1, PinnedProject::query()->whereBelongsTo($data->member, 'member')->count());
        $pin = PinnedProject::query()->firstOrFail();
        $this->assertSame($data->organization->getKey(), $pin->organization_id);
    }

    public function test_pin_fails_for_a_project_the_employee_cannot_see(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['project_id']);
        $this->assertSame(0, PinnedProject::query()->count());
    }

    public function test_pin_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $project = Project::factory()->isPublic()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['project_id']);
    }

    public function test_pin_works_for_a_private_project_when_the_member_can_see_all_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $project = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.pinned_project_ids', [$project->getKey()]);
    }

    public function test_unpin_only_removes_the_own_pin(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        PinnedProject::factory()->forMember($data->member)->forProject($project)->create();
        PinnedProject::factory()->forMember($data->ownerMember)->forProject($project)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.project-shortcuts.unpin', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $this->assertResponseCode($response, 204);
        $this->assertSame(0, PinnedProject::query()->whereBelongsTo($data->member, 'member')->count());
        $this->assertSame(1, PinnedProject::query()->whereBelongsTo($data->ownerMember, 'member')->count());
    }

    public function test_unpin_fails_for_a_project_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->isPublic()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.project-shortcuts.unpin', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_pins_are_deleted_with_the_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        PinnedProject::factory()->forMember($data->member)->forProject($project)->create();

        // Act
        $project->delete();

        // Assert
        $this->assertSame(0, PinnedProject::query()->count());
    }
}
