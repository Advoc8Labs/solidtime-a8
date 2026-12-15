<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\BillableRateService;
use App\Service\MemberSettingsService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * A8: a billable rate change applies to new time entries; existing time entries are re-priced only when the request
 * sets update_existing_time_entries. Runs against the real BillableRateService (no mocks).
 */
#[UsesClass(MemberController::class)]
#[UsesClass(ProjectController::class)]
#[UsesClass(ProjectMemberController::class)]
#[UsesClass(OrganizationController::class)]
#[UsesClass(BillableRateService::class)]
#[UsesClass(MemberSettingsService::class)]
class BillableRateChangeEndpointTest extends ApiEndpointTestAbstract
{
    private const int OLD_RATE = 10000;

    private const int NEW_RATE = 15000;

    /**
     * @return object{data: object{user: User, organization: Organization, member: Member, owner: User, ownerMember: Member}, project: Project, entry: TimeEntry}
     */
    private function arrange(?int $organizationRate = null, ?int $memberRate = null, ?int $projectRate = null): object
    {
        $data = $this->createUserWithRole(Role::Owner);
        $data->organization->billable_rate = $organizationRate;
        $data->organization->save();
        $data->member->billable_rate = $memberRate;
        $data->member->save();
        $project = Project::factory()->forOrganization($data->organization)->create([
            'is_billable' => true,
            'billable_rate' => $projectRate,
        ]);
        $entry = TimeEntry::factory()
            ->forMember($data->member)
            ->forProject($project)
            ->billableRate(self::OLD_RATE)
            ->startWithDuration(Carbon::now()->subDays(3)->startOfHour(), 3600)
            ->create();
        Passport::actingAs($data->user);

        return (object) ['data' => $data, 'project' => $project, 'entry' => $entry];
    }

    /**
     * Tracks a new billable hour through the API and returns its stored billable rate.
     */
    private function trackNewEntry(Organization $organization, Member $member, Project $project): ?int
    {
        $response = $this->postJson(route('api.v1.time-entries.store', [$organization->getKey()]), [
            'member_id' => $member->getKey(),
            'project_id' => $project->getKey(),
            'start' => Carbon::now()->subHours(2)->startOfMinute()->utc()->toIso8601ZuluString(),
            'end' => Carbon::now()->subHour()->startOfMinute()->utc()->toIso8601ZuluString(),
            'billable' => true,
        ]);
        $response->assertCreated();

        return TimeEntry::query()->findOrFail($response->json('data.id'))->billable_rate;
    }

    public function test_member_rate_change_keeps_existing_time_entries_by_default_and_applies_to_new_ones(): void
    {
        $arranged = $this->arrange(memberRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.members.update', [$arranged->data->organization->getKey(), $arranged->data->member->getKey()]), [
            'billable_rate' => self::NEW_RATE,
        ]);

        $response->assertOk();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_member_rate_change_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange(memberRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.members.update', [$arranged->data->organization->getKey(), $arranged->data->member->getKey()]), [
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => true,
        ]);

        $response->assertOk();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_bulk_member_rate_change_keeps_existing_time_entries_by_default_and_reprices_on_request(): void
    {
        $arranged = $this->arrange(memberRate: self::OLD_RATE);
        $url = route('api.v1.members.update-multiple', [$arranged->data->organization->getKey()]);

        $this->patchJson($url, [
            'members' => [['id' => $arranged->data->member->getKey(), 'billable_rate' => self::NEW_RATE]],
        ])->assertOk();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));

        $this->patchJson($url, [
            'members' => [['id' => $arranged->data->member->getKey(), 'billable_rate' => self::NEW_RATE + 1]],
            'update_existing_time_entries' => true,
        ])->assertOk();
        $this->assertSame(self::NEW_RATE + 1, $arranged->entry->refresh()->billable_rate);
    }

    public function test_project_rate_change_keeps_existing_time_entries_by_default_and_applies_to_new_ones(): void
    {
        $arranged = $this->arrange(projectRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.projects.update', [$arranged->data->organization->getKey(), $arranged->project->getKey()]), [
            'name' => $arranged->project->name,
            'color' => $arranged->project->color,
            'client_id' => null,
            'is_billable' => true,
            'billable_rate' => self::NEW_RATE,
        ]);

        $response->assertOk();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_project_rate_change_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange(projectRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.projects.update', [$arranged->data->organization->getKey(), $arranged->project->getKey()]), [
            'name' => $arranged->project->name,
            'color' => $arranged->project->color,
            'client_id' => null,
            'is_billable' => true,
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => true,
        ]);

        $response->assertOk();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_new_project_member_rate_keeps_existing_time_entries_by_default_and_applies_to_new_ones(): void
    {
        $arranged = $this->arrange(projectRate: self::OLD_RATE);

        $response = $this->postJson(route('api.v1.project-members.store', [$arranged->data->organization->getKey(), $arranged->project->getKey()]), [
            'member_id' => $arranged->data->member->getKey(),
            'billable_rate' => self::NEW_RATE,
        ]);

        $response->assertCreated();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_new_project_member_rate_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange(projectRate: self::OLD_RATE);

        $response = $this->postJson(route('api.v1.project-members.store', [$arranged->data->organization->getKey(), $arranged->project->getKey()]), [
            'member_id' => $arranged->data->member->getKey(),
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => true,
        ]);

        $response->assertCreated();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_project_member_rate_change_keeps_existing_time_entries_by_default_and_applies_to_new_ones(): void
    {
        $arranged = $this->arrange();
        $projectMember = ProjectMember::factory()->forProject($arranged->project)->forMember($arranged->data->member)->create([
            'billable_rate' => self::OLD_RATE,
        ]);

        $response = $this->putJson(route('api.v1.project-members.update', [$arranged->data->organization->getKey(), $projectMember->getKey()]), [
            'billable_rate' => self::NEW_RATE,
        ]);

        $response->assertOk();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_project_member_rate_change_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange();
        $projectMember = ProjectMember::factory()->forProject($arranged->project)->forMember($arranged->data->member)->create([
            'billable_rate' => self::OLD_RATE,
        ]);

        $response = $this->putJson(route('api.v1.project-members.update', [$arranged->data->organization->getKey(), $projectMember->getKey()]), [
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => true,
        ]);

        $response->assertOk();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_removing_a_project_member_with_a_rate_keeps_existing_time_entries_by_default(): void
    {
        $arranged = $this->arrange(projectRate: self::NEW_RATE);
        $projectMember = ProjectMember::factory()->forProject($arranged->project)->forMember($arranged->data->member)->create([
            'billable_rate' => self::OLD_RATE,
        ]);

        $response = $this->deleteJson(route('api.v1.project-members.destroy', [$arranged->data->organization->getKey(), $projectMember->getKey()]));

        $response->assertNoContent();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        // The project is public by default, so the member can still track time on it, at the project rate
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_removing_a_project_member_with_a_rate_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange(projectRate: self::NEW_RATE);
        $projectMember = ProjectMember::factory()->forProject($arranged->project)->forMember($arranged->data->member)->create([
            'billable_rate' => self::OLD_RATE,
        ]);

        $response = $this->deleteJson(route('api.v1.project-members.destroy', [
            $arranged->data->organization->getKey(),
            $projectMember->getKey(),
            'update_existing_time_entries' => true,
        ]));

        $response->assertNoContent();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_organization_rate_change_keeps_existing_time_entries_by_default_and_applies_to_new_ones(): void
    {
        $arranged = $this->arrange(organizationRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.organizations.update', [$arranged->data->organization->getKey()]), [
            'billable_rate' => self::NEW_RATE,
        ]);

        $response->assertOk();
        $this->assertSame(self::OLD_RATE, $arranged->entry->refresh()->billable_rate);
        $this->assertSame(self::NEW_RATE, $this->trackNewEntry($arranged->data->organization, $arranged->data->member, $arranged->project));
    }

    public function test_organization_rate_change_reprices_existing_time_entries_on_request(): void
    {
        $arranged = $this->arrange(organizationRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.organizations.update', [$arranged->data->organization->getKey()]), [
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => true,
        ]);

        $response->assertOk();
        $this->assertSame(self::NEW_RATE, $arranged->entry->refresh()->billable_rate);
    }

    public function test_update_existing_time_entries_must_be_a_boolean(): void
    {
        $arranged = $this->arrange(memberRate: self::OLD_RATE);

        $response = $this->putJson(route('api.v1.members.update', [$arranged->data->organization->getKey(), $arranged->data->member->getKey()]), [
            'billable_rate' => self::NEW_RATE,
            'update_existing_time_entries' => 'sometimes',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['update_existing_time_entries']);
    }
}
