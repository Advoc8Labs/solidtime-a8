<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Enums\Role;
use App\Models\AllocationWeek;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\MemberService;
use App\Service\UserService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(MemberService::class)]
#[CoversClass(UserService::class)]
class MemberServiceTest extends TestCaseWithDatabase
{
    private MemberService $memberService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberService = app(MemberService::class);
    }

    public function test_change_ownership_fails_if_member_is_not_part_of_organization(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $otherOrganization = Organization::factory()->create();
        $newOwner = Member::factory()->forOrganization($otherOrganization)->create();

        // Act
        $this->expectException(InvalidArgumentException::class);
        $this->memberService->changeOwnership($organization, $newOwner);

        // Assert
        $this->assertDatabaseHas(Organization::class, [
            'id' => $organization->getKey(),
            'user_id' => null,
        ]);
    }

    public function test_change_ownership_changes_ownership_to_new_member(): void
    {
        $organization = Organization::factory()->create();
        $newOwner = User::factory()->create();
        $oldOwner = User::factory()->create();
        $newOwnerMember = Member::factory()->forUser($newOwner)->forOrganization($organization)->role(Role::Admin)->create();
        $oldOwnerMember = Member::factory()->forUser($oldOwner)->forOrganization($organization)->role(Role::Owner)->create();

        // Act
        $this->memberService->changeOwnership($organization, $newOwnerMember);

        // Assert
        $this->assertSame($newOwner->getKey(), $organization->refresh()->user_id);
        $this->assertSame(Role::Owner->value, $newOwnerMember->refresh()->role);
        $this->assertSame(Role::Admin->value, $oldOwnerMember->refresh()->role);
    }

    public function test_make_member_to_placeholder_does_not_copy_the_credentials_and_account_state_of_the_user(): void
    {
        // Arrange
        $user = User::factory()->create([
            'password' => Hash::make('secret-password'),
            'remember_token' => 'remember-me-token',
            'two_factor_secret' => 'two-factor-secret',
            'two_factor_recovery_codes' => 'two-factor-recovery-codes',
            'two_factor_confirmed_at' => '2026-09-16 10:00:00',
            'email_verified_at' => '2026-09-16 09:00:00',
            'pending_email' => 'pending@example.com',
            'profile_photo_path' => 'profile-photos/photo.png',
        ]);
        $organization = Organization::factory()->create();
        $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create();

        // Act
        $this->memberService->makeMemberToPlaceholder($member);

        // Assert
        $member->refresh();
        $placeholderUser = $member->user;
        $this->assertTrue($placeholderUser->is_placeholder);
        $this->assertSame($user->email, $placeholderUser->email);
        $this->assertNull($placeholderUser->password);
        $this->assertNull($placeholderUser->remember_token);
        $this->assertNull($placeholderUser->two_factor_secret);
        $this->assertNull($placeholderUser->two_factor_recovery_codes);
        $this->assertNull($placeholderUser->two_factor_confirmed_at);
        $this->assertNull($placeholderUser->email_verified_at);
        $this->assertNull($placeholderUser->pending_email);
        $this->assertNull($placeholderUser->current_team_id);
        $this->assertNull($placeholderUser->profile_photo_path);
        // the user the placeholder was created from keeps their own credentials and state
        $user->refresh();
        $this->assertTrue(Hash::check('secret-password', (string) $user->password));
        $this->assertSame('two-factor-secret', $user->two_factor_secret);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('pending@example.com', $user->pending_email);
        $this->assertSame('profile-photos/photo.png', $user->profile_photo_path);
    }

    public function test_make_member_to_placeholder_creates_new_user_based_on_member_and_changes_member_to_placeholder(): void
    {
        // Arrange
        $user = User::factory()->create();
        $organization = Organization::factory()->create();
        $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create();
        $timeEntry = TimeEntry::factory()->forOrganization($organization)->forMember($member)->create();
        $project = Project::factory()->forOrganization($organization)->create();
        $projectMember = ProjectMember::factory()->forProject($project)->forMember($member)->create();
        // Note: create other user, organization, member, time entry and project member to check that they are not changed
        $otherUser = User::factory()->create();
        $otherOrganization = Organization::factory()->create();
        $otherMember = Member::factory()->forOrganization($otherOrganization)->forUser($otherUser)->role(Role::Employee)->create();
        $otherTimeEntry = TimeEntry::factory()->forOrganization($otherOrganization)->forMember($otherMember)->create();
        $otherProject = Project::factory()->forOrganization($otherOrganization)->create();
        $otherProjectMember = ProjectMember::factory()->forProject($otherProject)->forMember($otherMember)->create();

        // Act
        $this->memberService->makeMemberToPlaceholder($member);

        // Assert
        $member->refresh();
        $timeEntry->refresh();
        $projectMember->refresh();
        $placeholderUser = $member->user;
        $this->assertTrue($placeholderUser->is_placeholder);
        $this->assertSame(Role::Placeholder->value, $member->role);
        $this->assertSame($organization->getKey(), $member->organization_id);
        $this->assertSame($placeholderUser->getKey(), $projectMember->user_id);
        $this->assertSame($member->getKey(), $projectMember->member_id);
        $this->assertSame($placeholderUser->getKey(), $timeEntry->user_id);
        $this->assertSame($member->getKey(), $timeEntry->member_id);
        $this->assertSame(1, $user->organizations()->count());
        // Note: check that other user did not change
        $otherMember->refresh();
        $otherTimeEntry->refresh();
        $otherProjectMember->refresh();
        $otherUser->refresh();
        $this->assertFalse($otherUser->is_placeholder);
        $this->assertSame(Role::Employee->value, $otherMember->role);
        $this->assertSame($otherOrganization->getKey(), $otherMember->organization_id);
        $this->assertSame($otherUser->getKey(), $otherProjectMember->user_id);
        $this->assertSame($otherMember->getKey(), $otherProjectMember->member_id);
        $this->assertSame($otherUser->getKey(), $otherTimeEntry->user_id);
        $this->assertSame($otherMember->getKey(), $otherTimeEntry->member_id);
        $this->assertSame(1, $otherUser->organizations()->count());
    }

    public function test_make_member_to_placeholder_resets_current_organization_of_user_if_user_is_no_longer_member_to_newly_created_organization(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $user = User::factory()->forCurrentOrganization($organization)->create();
        $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create();

        // Act
        $this->memberService->makeMemberToPlaceholder($member);

        // Assert
        $user->refresh();
        $this->assertNotNull($user->current_team_id);
        $this->assertNotSame($organization->id, $user->current_team_id);
    }

    public function test_make_member_to_placeholder_resets_current_organization_of_user_if_user_is_no_longer_member_to_already_existing_other_organization(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $user = User::factory()->forCurrentOrganization($organization)->create();
        $member = Member::factory()->forOrganization($organization)->forUser($user)->role(Role::Employee)->create();

        $otherOrganization = Organization::factory()->create();
        $otherMember = Member::factory()->forOrganization($otherOrganization)->forUser($user)->role(Role::Employee)->create();

        // Act
        $this->memberService->makeMemberToPlaceholder($member);

        // Assert
        $user->refresh();
        $this->assertNotNull($user->current_team_id);
        $this->assertSame($otherOrganization->id, $user->current_team_id);
    }

    public function test_assign_organization_entities_to_different_member_without_any_entries(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $project = Project::factory()->forOrganization($organization)->create();
        $otherUser = User::factory()->create();
        $fromUser = User::factory()->create();
        $toUser = User::factory()->create();
        $otherUserMember = Member::factory()->forOrganization($organization)->forUser($otherUser)->create();
        $fromUserMember = Member::factory()->forOrganization($organization)->forUser($fromUser)->create();
        $toUserMember = Member::factory()->forOrganization($organization)->forUser($toUser)->create();
        TimeEntry::factory()->forOrganization($organization)->forMember($otherUserMember)->createMany(3);
        TimeEntry::factory()->forOrganization($organization)->forMember($fromUserMember)->createMany(3);
        ProjectMember::factory()->forProject($project)->forMember($otherUserMember)->create();
        ProjectMember::factory()->forProject($project)->forMember($fromUserMember)->create();

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromUserMember, $toUserMember);

        // Assert
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($toUser, 'user')->count());
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($otherUser, 'user')->count());
        $this->assertSame(0, TimeEntry::query()->whereBelongsTo($fromUser, 'user')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($toUser, 'user')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($otherUser, 'user')->count());
        $this->assertSame(0, ProjectMember::query()->whereBelongsTo($fromUser, 'user')->count());

        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($toUserMember, 'member')->count());
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($otherUserMember, 'member')->count());
        $this->assertSame(0, TimeEntry::query()->whereBelongsTo($fromUserMember, 'member')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($toUserMember, 'member')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($otherUserMember, 'member')->count());
        $this->assertSame(0, ProjectMember::query()->whereBelongsTo($fromUserMember, 'member')->count());
    }

    public function test_assign_organization_entities_to_different_member_deletes_running_time_entries_of_the_member(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $fromUser = User::factory()->create();
        $toUser = User::factory()->create();
        $fromUserMember = Member::factory()->forOrganization($organization)->forUser($fromUser)->create();
        $toUserMember = Member::factory()->forOrganization($organization)->forUser($toUser)->create();
        $runningTimeEntryOfFromMember = TimeEntry::factory()->forOrganization($organization)->forMember($fromUserMember)->active()->create();
        TimeEntry::factory()->forOrganization($organization)->forMember($fromUserMember)->createMany(2);
        $runningTimeEntryOfToMember = TimeEntry::factory()->forOrganization($organization)->forMember($toUserMember)->active()->create();

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromUserMember, $toUserMember);

        // Assert
        $this->assertDatabaseMissing(TimeEntry::class, [
            'id' => $runningTimeEntryOfFromMember->getKey(),
        ]);
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($toUserMember, 'member')->count());
        $this->assertSame([$runningTimeEntryOfToMember->getKey()], TimeEntry::query()->whereBelongsTo($toUser, 'user')->whereNull('end')->pluck('id')->all());
        $this->assertSame(0, TimeEntry::query()->whereBelongsTo($fromUserMember, 'member')->count());
    }

    public function test_assign_organization_entities_to_different_member_with_entries(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $project = Project::factory()->forOrganization($organization)->create();
        $otherUser = User::factory()->create();
        $fromUser = User::factory()->create();
        $toUser = User::factory()->create();
        $otherUserMember = Member::factory()->forOrganization($organization)->forUser($otherUser)->create();
        $fromUserMember = Member::factory()->forOrganization($organization)->forUser($fromUser)->create();
        $toUserMember = Member::factory()->forOrganization($organization)->forUser($toUser)->create();
        TimeEntry::factory()->forOrganization($organization)->forMember($otherUserMember)->createMany(3);
        TimeEntry::factory()->forOrganization($organization)->forMember($fromUserMember)->createMany(3);
        TimeEntry::factory()->forOrganization($organization)->forMember($toUserMember)->createMany(3);
        ProjectMember::factory()->forProject($project)->forMember($otherUserMember)->create([
            'billable_rate' => 1,
        ]);
        ProjectMember::factory()->forProject($project)->forMember($fromUserMember)->create([
            'billable_rate' => 2,
        ]);
        ProjectMember::factory()->forProject($project)->forMember($toUserMember)->create([
            'billable_rate' => 3,
        ]);

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromUserMember, $toUserMember);

        // Assert
        $this->assertSame(6, TimeEntry::query()->whereBelongsTo($toUser, 'user')->count());
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($otherUser, 'user')->count());
        $this->assertSame(0, TimeEntry::query()->whereBelongsTo($fromUser, 'user')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($toUser, 'user')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($otherUser, 'user')->count());
        $this->assertSame(0, ProjectMember::query()->whereBelongsTo($fromUser, 'user')->count());

        $this->assertSame(6, TimeEntry::query()->whereBelongsTo($toUserMember, 'member')->count());
        $this->assertSame(3, TimeEntry::query()->whereBelongsTo($otherUserMember, 'member')->count());
        $this->assertSame(0, TimeEntry::query()->whereBelongsTo($fromUserMember, 'member')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($toUserMember, 'member')->count());
        $this->assertSame(1, ProjectMember::query()->whereBelongsTo($otherUserMember, 'member')->count());
        $this->assertSame(0, ProjectMember::query()->whereBelongsTo($fromUserMember, 'member')->count());

        $this->assertDatabaseCount(ProjectMember::class, 2);
        $this->assertDatabaseHas(ProjectMember::class, [
            'project_id' => $project->id,
            'member_id' => $toUserMember->id,
            'billable_rate' => 3,
        ]);
        $this->assertDatabaseHas(ProjectMember::class, [
            'project_id' => $project->id,
            'member_id' => $otherUserMember->id,
            'billable_rate' => 1,
        ]);
    }

    public function test_add_member_merges_placeholder_with_same_email_in_different_case(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $user = User::factory()->create(['email' => 'user@example.com']);
        $placeholderUser = User::factory()->placeholder()->create(['email' => 'User@Example.com']);
        $placeholderMember = Member::factory()->forOrganization($organization)->forUser($placeholderUser)->role(Role::Placeholder)->create();
        $timeEntry = TimeEntry::factory()->forMember($placeholderMember)->create();

        // Act
        $newMember = $this->memberService->addMember($user, $organization, Role::Employee);

        // Assert
        $this->assertDatabaseMissing(Member::class, ['id' => $placeholderMember->getKey()]);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $timeEntry->getKey(), 'member_id' => $newMember->getKey(), 'user_id' => $user->getKey()]);
    }

    public function test_remove_member_deletes_the_plan_lines_of_the_member(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $member = Member::factory()->forOrganization($organization)->role(Role::Employee)->create();
        $otherMember = Member::factory()->forOrganization($organization)->create();
        $project = Project::factory()->forOrganization($organization)->create();
        $line = ProjectAllocation::factory()->forProject($project)->forMember($member)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 3600)->create();
        $otherLine = ProjectAllocation::factory()->forProject($project)->forMember($otherMember)->create();

        // Act
        $this->memberService->removeMember($member, $organization);

        // Assert
        $this->assertDatabaseMissing(Member::class, ['id' => $member->getKey()]);
        $this->assertDatabaseMissing(ProjectAllocation::class, ['id' => $line->getKey()]);
        $this->assertSame(0, AllocationWeek::query()->where('allocation_id', $line->getKey())->count());
        $this->assertDatabaseHas(ProjectAllocation::class, ['id' => $otherLine->getKey()]);
    }

    public function test_assign_organization_entities_to_different_member_moves_plan_lines_and_merges_lines_on_the_same_project(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $fromMember = Member::factory()->forOrganization($organization)->create();
        $toMember = Member::factory()->forOrganization($organization)->create();
        $projectOnlyFrom = Project::factory()->forOrganization($organization)->create();
        $projectBoth = Project::factory()->forOrganization($organization)->create();
        $movedLine = ProjectAllocation::factory()->forProject($projectOnlyFrom)->forMember($fromMember)
            ->withWeeks(Carbon::parse('2026-12-07'), 1, 3600)->create();
        $mergedLine = ProjectAllocation::factory()->forProject($projectBoth)->forMember($fromMember)
            ->withWeeks(Carbon::parse('2026-12-07'), 2, 2 * 3600)->create(['note' => 'From the placeholder']);
        $targetLine = ProjectAllocation::factory()->forProject($projectBoth)->forMember($toMember)
            ->withWeeks(Carbon::parse('2026-12-14'), 2, 3600)->create();

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromMember, $toMember);

        // Assert
        $this->assertSame($toMember->getKey(), $movedLine->refresh()->member_id);
        $this->assertSame(3600, (int) AllocationWeek::query()->where('allocation_id', $movedLine->getKey())->sum('seconds'));
        $this->assertDatabaseMissing(ProjectAllocation::class, ['id' => $mergedLine->getKey()]);
        $weeks = AllocationWeek::query()->where('allocation_id', $targetLine->getKey())->orderBy('week_start')->get()
            ->mapWithKeys(fn (AllocationWeek $week): array => [$week->week_start->toDateString() => $week->seconds])
            ->all();
        $this->assertSame(['2026-12-07' => 7200, '2026-12-14' => 10800, '2026-12-21' => 3600], $weeks);
        $this->assertSame('From the placeholder', $targetLine->refresh()->note);
        $this->assertSame(0, ProjectAllocation::query()->where('member_id', $fromMember->getKey())->count());
    }

    public function test_assign_organization_entities_to_different_member_moves_the_approver_role_and_keeps_the_approver(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $lead = Member::factory()->forOrganization($organization)->create();
        $fromMember = Member::factory()->forOrganization($organization)->create(['timesheet_approver_member_id' => $lead->getKey()]);
        $toMember = Member::factory()->forOrganization($organization)->create();
        $approvedByFrom = Member::factory()->forOrganization($organization)->create(['timesheet_approver_member_id' => $fromMember->getKey()]);

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromMember, $toMember);

        // Assert
        $this->assertSame($toMember->getKey(), $approvedByFrom->refresh()->timesheet_approver_member_id);
        $this->assertSame($lead->getKey(), $toMember->refresh()->timesheet_approver_member_id);
    }

    public function test_assign_organization_entities_to_different_member_never_makes_a_member_its_own_approver(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $fromMember = Member::factory()->forOrganization($organization)->create();
        $toMember = Member::factory()->forOrganization($organization)->create(['timesheet_approver_member_id' => $fromMember->getKey()]);
        $fromMember->update(['timesheet_approver_member_id' => $toMember->getKey()]);

        // Act
        $this->memberService->assignOrganizationEntitiesToDifferentMember($organization, $fromMember, $toMember);

        // Assert
        $this->assertNull($toMember->refresh()->timesheet_approver_member_id);
    }
}
