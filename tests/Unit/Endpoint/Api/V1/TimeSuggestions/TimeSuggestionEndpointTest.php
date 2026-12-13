<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\TimeSuggestions;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ProjectShortcutController;
use App\Http\Controllers\Api\V1\TimeSuggestions\TimeSuggestionController;
use App\Models\CalendarEventMapping;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PinnedProject;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Service\DeletionService;
use App\Service\ProjectShortcutService;
use App\Service\TimeSuggestions\CalendarEventSignature;
use App\Service\TimeSuggestions\HistoryCalendarEventMatcher;
use App\Service\TimeSuggestions\TimeSuggestionService;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(TimeSuggestionController::class)]
#[UsesClass(TimeSuggestionService::class)]
#[UsesClass(HistoryCalendarEventMatcher::class)]
#[UsesClass(CalendarEventSignature::class)]
#[UsesClass(ProjectShortcutController::class)]
#[UsesClass(ProjectShortcutService::class)]
class TimeSuggestionEndpointTest extends ApiEndpointTestAbstract
{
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

    private function publicProject(Organization $organization, array $attributes = []): Project
    {
        return Project::factory()->forOrganization($organization)->isPublic()->create($attributes);
    }

    private function task(Project $project, array $attributes = []): Task
    {
        return Task::factory()->forProject($project)->forOrganization($project->organization)->create($attributes);
    }

    // ── Suggestions ──────────────────────────────────────────────────

    public function test_index_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey()]));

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
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$otherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_returns_pinned_scheduled_and_recent_with_the_client_of_the_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $client = Client::factory()->forOrganization($data->organization)->create(['name' => 'Acme']);
        $pinnedProject = $this->publicProject($data->organization, ['name' => 'Pinned', 'client_id' => $client->getKey()]);
        $pinnedTask = $this->task($pinnedProject, ['name' => 'Design']);
        $scheduledProject = $this->publicProject($data->organization, ['name' => 'Scheduled', 'client_id' => $client->getKey()]);
        $recentProject = $this->publicProject($data->organization, ['name' => 'Recent']);
        $recentTask = $this->task($recentProject, ['name' => 'Build']);
        PinnedProject::factory()->forMember($data->member)->forProject($pinnedProject, $pinnedTask)->create();
        ProjectAllocation::factory()->forProject($scheduledProject)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * 3600)->create(['role_label' => 'Designer']);
        TimeEntry::factory()->forMember($data->member)->forTask($recentTask)
            ->startWithDuration(Carbon::parse('2026-12-15 09:00:00'), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.week_start', '2026-12-14');
        $response->assertJsonCount(1, 'data.pinned');
        $response->assertJsonPath('data.pinned.0.project_id', $pinnedProject->getKey());
        $response->assertJsonPath('data.pinned.0.task_id', $pinnedTask->getKey());
        $response->assertJsonPath('data.pinned.0.task_name', 'Design');
        $response->assertJsonPath('data.pinned.0.client_id', $client->getKey());
        $response->assertJsonPath('data.pinned.0.client_name', 'Acme');
        $this->assertNotNull($response->json('data.pinned.0.pin_id'));
        $response->assertJsonCount(1, 'data.scheduled');
        $response->assertJsonPath('data.scheduled.0.project_id', $scheduledProject->getKey());
        $response->assertJsonPath('data.scheduled.0.task_id', null);
        $response->assertJsonPath('data.scheduled.0.role_label', 'Designer');
        $response->assertJsonPath('data.scheduled.0.planned_seconds', 8 * 3600);
        $response->assertJsonPath('data.scheduled.0.client_name', 'Acme');
        $response->assertJsonCount(1, 'data.recent');
        $response->assertJsonPath('data.recent.0.project_id', $recentProject->getKey());
        $response->assertJsonPath('data.recent.0.task_id', $recentTask->getKey());
        $response->assertJsonPath('data.recent.0.client_id', null);
        $response->assertJsonPath('data.recent.0.last_tracked_at', '2026-12-15T09:00:00Z');
    }

    public function test_pinned_combinations_are_not_repeated_under_scheduled_or_recent(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        $task = $this->task($project);
        // Scheduled lines are for the project, pinning the project without a task hides the line
        PinnedProject::factory()->forMember($data->member)->forProject($project)->create();
        PinnedProject::factory()->forMember($data->member)->forProject($project, $task)->create();
        ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * 3600)->create();
        TimeEntry::factory()->forMember($data->member)->forTask($task)
            ->startWithDuration(Carbon::parse('2026-12-15 09:00:00'), 3600)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2026-12-15 11:00:00'), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(2, 'data.pinned');
        $response->assertJsonCount(0, 'data.scheduled');
        $response->assertJsonCount(0, 'data.recent');
    }

    public function test_index_only_contains_the_members_own_usable_suggestions(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($data->organization)->create();
        $visible = $this->publicProject($data->organization);
        $archived = $this->publicProject($data->organization, ['archived_at' => Carbon::now()]);
        $private = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        $doneTask = $this->task($visible, ['done_at' => Carbon::now()]);
        // Someone else's pin, plan line and time
        PinnedProject::factory()->forMember($colleague)->forProject($visible)->create();
        ProjectAllocation::factory()->forProject($visible)->forMember($colleague)
            ->withWeeks(Carbon::parse('2026-12-14'), 1, 8 * 3600)->create();
        TimeEntry::factory()->forMember($colleague)->forProject($visible)
            ->startWithDuration(Carbon::parse('2026-12-15 09:00:00'), 3600)->create();
        // Own suggestions that can not be used
        PinnedProject::factory()->forMember($data->member)->forProject($archived)->create();
        PinnedProject::factory()->forMember($data->member)->forProject($private)->create();
        TimeEntry::factory()->forMember($data->member)->forTask($doneTask)
            ->startWithDuration(Carbon::parse('2026-12-15 09:00:00'), 3600)->create();
        // Own time that is too old
        TimeEntry::factory()->forMember($data->member)->forProject($visible)
            ->startWithDuration(Carbon::parse('2026-11-01 09:00:00'), 3600)->create();
        // Own plan line in another week
        ProjectAllocation::factory()->forProject($this->publicProject($data->organization))->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 8 * 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey()]));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonCount(0, 'data.pinned');
        $response->assertJsonCount(0, 'data.scheduled');
        $response->assertJsonCount(0, 'data.recent');
    }

    public function test_index_uses_the_week_of_the_given_day(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        ProjectAllocation::factory()->forProject($project)->forMember($data->member)
            ->withWeeks(Carbon::parse('2026-12-21'), 1, 4 * 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey(), 'week' => '2026-12-24']));

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.week_start', '2026-12-21');
        $response->assertJsonPath('data.scheduled.0.project_id', $project->getKey());
    }

    // ── Pins ─────────────────────────────────────────────────────────

    public function test_pin_store_creates_a_pin_and_returns_the_existing_one_when_pinned_again(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        $task = $this->task($project);
        Passport::actingAs($data->user);
        $url = route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]);

        // Act
        $first = $this->postJson($url, ['project_id' => $project->getKey(), 'task_id' => $task->getKey()]);
        $second = $this->postJson($url, ['project_id' => $project->getKey(), 'task_id' => $task->getKey()]);
        $projectOnly = $this->postJson($url, ['project_id' => $project->getKey()]);

        // Assert
        $this->assertResponseCode($first, 201);
        $this->assertResponseCode($second, 200);
        $this->assertResponseCode($projectOnly, 201);
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $projectOnly->assertJsonPath('data.task_id', null);
        $this->assertDatabaseCount('pinned_projects', 2);
        $this->assertDatabaseHas('pinned_projects', [
            'member_id' => $data->member->getKey(),
            'organization_id' => $data->organization->getKey(),
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
        ]);
    }

    public function test_pin_store_rejects_projects_and_tasks_the_member_can_not_use(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        $otherProject = $this->publicProject($data->organization);
        $taskOfOtherProject = $this->task($otherProject);
        $private = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        $archived = $this->publicProject($data->organization, ['archived_at' => Carbon::now()]);
        $foreign = Project::factory()->isPublic()->create();
        Passport::actingAs($data->user);
        $url = route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]);

        // Act & Assert
        $this->postJson($url, ['project_id' => $project->getKey(), 'task_id' => $taskOfOtherProject->getKey()])
            ->assertUnprocessable()->assertJsonValidationErrors(['task_id']);
        $this->postJson($url, ['project_id' => $private->getKey()])->assertUnprocessable()->assertJsonValidationErrors(['project_id']);
        $this->postJson($url, ['project_id' => $archived->getKey()])->assertUnprocessable()->assertJsonValidationErrors(['project_id']);
        $this->postJson($url, ['project_id' => $foreign->getKey()])->assertUnprocessable()->assertJsonValidationErrors(['project_id']);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['project_id']);
        $this->assertDatabaseCount('pinned_projects', 0);
    }

    public function test_employee_can_pin_a_private_project_they_are_a_member_of(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->isPrivate()->addMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ]);

        // Assert
        $this->assertResponseCode($response, 201);
    }

    public function test_pin_store_limits_the_number_of_pins(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        for ($i = 0; $i < TimeSuggestionService::MAX_PINS; $i++) {
            PinnedProject::factory()->forMember($data->member)->forProject($this->publicProject($data->organization))->create();
        }
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]), [
            'project_id' => $this->publicProject($data->organization)->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['project_id']);
    }

    public function test_pin_store_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]), [
            'project_id' => $this->publicProject($data->organization)->getKey(),
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_pin_destroy_only_removes_the_members_own_pin(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($data->organization)->create();
        $own = PinnedProject::factory()->forMember($data->member)->forProject($this->publicProject($data->organization))->create();
        $theirs = PinnedProject::factory()->forMember($colleague)->forProject($this->publicProject($data->organization))->create();
        Passport::actingAs($data->user);

        // Act
        $forbidden = $this->deleteJson(route('api.v1.time-suggestions.pins.destroy', [$data->organization->getKey(), $theirs->getKey()]));
        $deleted = $this->deleteJson(route('api.v1.time-suggestions.pins.destroy', [$data->organization->getKey(), $own->getKey()]));

        // Assert
        $forbidden->assertForbidden();
        $this->assertResponseCode($deleted, 204);
        $this->assertDatabaseMissing('pinned_projects', ['id' => $own->getKey()]);
        $this->assertDatabaseHas('pinned_projects', ['id' => $theirs->getKey()]);
    }

    public function test_pin_destroy_fails_for_a_pin_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $other = $this->createUserWithRole(Role::Owner);
        $pin = PinnedProject::factory()->forMember($other->member)->forProject($this->publicProject($other->organization))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.time-suggestions.pins.destroy', [$data->organization->getKey(), $pin->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas('pinned_projects', ['id' => $pin->getKey()]);
    }

    // ── Calendar matching ────────────────────────────────────────────

    private function match(object $data, array $events): TestResponse
    {
        return $this->postJson(route('api.v1.time-suggestions.calendar-matches', [$data->organization->getKey()]), ['events' => $events]);
    }

    public function test_calendar_match_uses_the_most_recent_event_with_a_similar_title(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $old = $this->publicProject($data->organization);
        $new = $this->publicProject($data->organization);
        $task = $this->task($new);
        CalendarEventMapping::factory()->forEvent('Acme weekly sync call')->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(),
            'project_id' => $old->getKey(), 'last_used_at' => Carbon::now()->subWeeks(3),
        ]);
        CalendarEventMapping::factory()->forEvent('Acme: weekly sync')->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(),
            'project_id' => $new->getKey(), 'task_id' => $task->getKey(), 'last_used_at' => Carbon::now()->subWeek(),
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->match($data, [
            ['key' => 'a', 'title' => 'ACME Weekly Sync – 16.12.'],
            ['key' => 'b', 'title' => 'Dentist'],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.key', 'a');
        $response->assertJsonPath('data.0.project_id', $new->getKey());
        $response->assertJsonPath('data.0.task_id', $task->getKey());
        $response->assertJsonPath('data.0.matched_by', 'title');
        $response->assertJsonPath('data.1.key', 'b');
        $response->assertJsonPath('data.1.project_id', null);
    }

    public function test_calendar_match_uses_the_same_attendees_and_ignores_the_users_own_email(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        CalendarEventMapping::factory()->forEvent('Kickoff', ['jane@client.test', 'joe@client.test'])->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(),
            'project_id' => $project->getKey(),
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->match($data, [
            ['key' => 'same', 'title' => 'Budget review', 'attendees' => ['JOE@client.test', $data->user->email, 'jane@client.test']],
            ['key' => 'more', 'title' => 'Budget review', 'attendees' => ['jane@client.test', 'joe@client.test', 'max@client.test']],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.project_id', $project->getKey());
        $response->assertJsonPath('data.0.matched_by', 'attendees');
        $response->assertJsonPath('data.1.project_id', null);
    }

    public function test_calendar_match_accepts_the_signature_of_the_calendar_integration(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        CalendarEventMapping::factory()->forEvent('Design critique')->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(),
            'project_id' => $project->getKey(),
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->match($data, [
            ['key' => 'signed', 'signature' => CalendarEventSignature::fromEvent('Design critique', [])->encode()],
            ['key' => 'forged', 'signature' => 'not-a-signature', 'title' => 'Design critique'],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.project_id', $project->getKey());
        // An invalid signature falls back to the title
        $response->assertJsonPath('data.1.project_id', $project->getKey());
    }

    public function test_calendar_match_never_suggests_another_members_or_unusable_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($data->organization)->create();
        $visible = $this->publicProject($data->organization);
        $private = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        $doneTask = $this->task($visible, ['done_at' => Carbon::now()]);
        CalendarEventMapping::factory()->forEvent('Standup')->create([
            'member_id' => $colleague->getKey(), 'organization_id' => $data->organization->getKey(), 'project_id' => $visible->getKey(),
        ]);
        CalendarEventMapping::factory()->forEvent('Retro')->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(), 'project_id' => $private->getKey(),
        ]);
        CalendarEventMapping::factory()->forEvent('Planning')->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(),
            'project_id' => $visible->getKey(), 'task_id' => $doneTask->getKey(),
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->match($data, [
            ['key' => 'standup', 'title' => 'Standup'],
            ['key' => 'retro', 'title' => 'Retro'],
            ['key' => 'planning', 'title' => 'Planning'],
        ]);

        // Assert
        $this->assertResponseCode($response, 200);
        $response->assertJsonPath('data.0.project_id', null);
        $response->assertJsonPath('data.1.project_id', null);
        // A done task is dropped, the project stays
        $response->assertJsonPath('data.2.project_id', $visible->getKey());
        $response->assertJsonPath('data.2.task_id', null);
    }

    public function test_calendar_match_validates_the_events(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->match($data, [['key' => 'a'], ['key' => 'a', 'title' => 'x']]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['events.0.title', 'events.0.key']);
    }

    public function test_calendar_mapping_store_remembers_hashes_only_and_counts_uses(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $first = $this->publicProject($data->organization);
        $second = $this->publicProject($data->organization);
        Passport::actingAs($data->user);
        $url = route('api.v1.time-suggestions.calendar-mappings.store', [$data->organization->getKey()]);
        $body = ['title' => 'Secret project codename', 'attendees' => ['vip@client.test']];

        // Act
        $this->assertResponseCode($this->postJson($url, $body + ['project_id' => $first->getKey()]), 204);
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->assertResponseCode($this->postJson($url, $body + ['project_id' => $second->getKey()]), 204);

        // Assert
        $this->assertDatabaseCount('calendar_event_mappings', 1);
        $mapping = CalendarEventMapping::query()->firstOrFail();
        $this->assertSame($second->getKey(), $mapping->project_id);
        $this->assertSame(2, $mapping->use_count);
        $this->assertSame($data->member->getKey(), $mapping->member_id);
        $raw = json_encode(CalendarEventMapping::query()->toBase()->first());
        $this->assertStringNotContainsStringIgnoringCase('codename', $raw);
        $this->assertStringNotContainsStringIgnoringCase('vip@client.test', $raw);
        $this->match($data, [['key' => 'k', 'title' => 'Secret project codename']])
            ->assertJsonPath('data.0.project_id', $second->getKey());
    }

    public function test_calendar_mapping_store_rejects_projects_the_member_can_not_use(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $private = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-suggestions.calendar-mappings.store', [$data->organization->getKey()]), [
            'title' => 'Meeting', 'project_id' => $private->getKey(),
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['project_id']);
        $this->assertDatabaseCount('calendar_event_mappings', 0);
    }

    public function test_deleting_the_organization_removes_pins_and_mappings(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        PinnedProject::factory()->forMember($data->member)->forProject($project)->create();
        CalendarEventMapping::factory()->create([
            'member_id' => $data->member->getKey(), 'organization_id' => $data->organization->getKey(), 'project_id' => $project->getKey(),
        ]);

        // Act
        app(DeletionService::class)->deleteOrganization($data->organization);

        // Assert
        $this->assertDatabaseCount('pinned_projects', 0);
        $this->assertDatabaseCount('calendar_event_mappings', 0);
    }

    // ── Shared with the project picker ───────────────────────────────

    public function test_a_project_pinned_in_the_project_picker_shows_in_the_panel(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        Passport::actingAs($data->user);

        // Act
        $this->postJson(route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]), [
            'project_id' => $project->getKey(),
        ])->assertSuccessful();
        $response = $this->getJson(route('api.v1.time-suggestions.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data.pinned');
        $response->assertJsonPath('data.pinned.0.project_id', $project->getKey());
        $response->assertJsonPath('data.pinned.0.task_id', null);
    }

    public function test_a_project_pinned_in_the_panel_shows_in_the_project_picker_but_a_task_pin_does_not(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $projectPin = $this->publicProject($data->organization);
        $taskProject = $this->publicProject($data->organization);
        $task = $this->task($taskProject);
        Passport::actingAs($data->user);
        $url = route('api.v1.time-suggestions.pins.store', [$data->organization->getKey()]);

        // Act
        $this->postJson($url, ['project_id' => $projectPin->getKey()])->assertCreated();
        $this->postJson($url, ['project_id' => $taskProject->getKey(), 'task_id' => $task->getKey()])->assertCreated();
        $response = $this->getJson(route('api.v1.project-shortcuts.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame([$projectPin->getKey()], $response->json('data.pinned_project_ids'));
    }

    public function test_unpinning_a_project_in_the_project_picker_keeps_its_task_pins(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        $task = $this->task($project);
        $projectPin = PinnedProject::factory()->forMember($data->member)->forProject($project)->create();
        $taskPin = PinnedProject::factory()->forMember($data->member)->forProject($project, $task)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.project-shortcuts.unpin', [$data->organization->getKey(), $project->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing('pinned_projects', ['id' => $projectPin->getKey()]);
        $this->assertDatabaseHas('pinned_projects', ['id' => $taskPin->getKey()]);
    }

    public function test_pinning_a_project_in_the_project_picker_twice_keeps_one_project_pin_next_to_task_pins(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->publicProject($data->organization);
        $task = $this->task($project);
        PinnedProject::factory()->forMember($data->member)->forProject($project, $task)->create();
        Passport::actingAs($data->user);
        $url = route('api.v1.project-shortcuts.pin', [$data->organization->getKey()]);

        // Act
        $this->postJson($url, ['project_id' => $project->getKey()])->assertSuccessful();
        $this->postJson($url, ['project_id' => $project->getKey()])->assertSuccessful();

        // Assert
        $this->assertDatabaseCount('pinned_projects', 2);
        $this->assertDatabaseHas('pinned_projects', ['project_id' => $project->getKey(), 'task_id' => null]);
    }
}
