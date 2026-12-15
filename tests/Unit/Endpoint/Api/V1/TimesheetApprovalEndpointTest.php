<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Enums\TimesheetDayStatus;
use App\Http\Controllers\Api\V1\Timesheet\TimesheetApprovalController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\TimesheetDay;
use App\Models\User;
use App\Notifications\Timesheet\TimesheetApprovalUndoneNotification;
use App\Notifications\Timesheet\TimesheetReviewedNotification;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(TimesheetApprovalController::class)]
#[UsesClass(TimesheetService::class)]
class TimesheetApprovalEndpointTest extends ApiEndpointTestAbstract
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Kat (a manager) approves Jo's timesheet. Sam has no approver.
     *
     * @return object{organization: Organization, owner: User, ownerMember: Member, kat: User, katMember: Member, jo: User, joMember: Member, sam: User, samMember: Member}
     */
    private function team(): object
    {
        $data = $this->createUserWithRole(Role::Manager);
        $jo = User::factory()->create();
        $joMember = Member::factory()->forUser($jo)->forOrganization($data->organization)->role(Role::Employee)->create([
            'timesheet_approver_member_id' => $data->member->getKey(),
        ]);
        $sam = User::factory()->create();
        $samMember = Member::factory()->forUser($sam)->forOrganization($data->organization)->role(Role::Employee)->create();

        return (object) [
            'organization' => $data->organization,
            'owner' => $data->owner,
            'ownerMember' => $data->ownerMember,
            'kat' => $data->user,
            'katMember' => $data->member,
            'jo' => $jo,
            'joMember' => $joMember,
            'sam' => $sam,
            'samMember' => $samMember,
        ];
    }

    public function test_index_fails_for_members_who_approve_nobody(): void
    {
        // Arrange
        $team = $this->team();
        Passport::actingAs($team->sam);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.index', [$team->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_shows_an_approver_only_the_submitted_days_of_their_people(): void
    {
        // Arrange
        $team = $this->team();
        $joDay = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->katMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.index', [$team->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $joDay->getKey());
        $response->assertJsonPath('data.0.member_name', $team->jo->name);
    }

    public function test_index_can_list_approved_days(): void
    {
        // Arrange
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.index', [$team->organization->getKey(), 'status' => 'approved']));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.date', '2026-12-11');
        $response->assertJsonPath('data.0.reviewed_by_name', $team->kat->name);
    }

    public function test_owner_sees_every_submitted_day_except_their_own(): void
    {
        // Arrange
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->ownerMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.index', [$team->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(2, 'data');
    }

    public function test_approve_approves_submitted_days_and_notifies_the_member(): void
    {
        // Arrange
        $team = $this->team();
        $monday = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        $tuesday = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-15')->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$monday->getKey(), $tuesday->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.status', 'approved');
        $response->assertJsonPath('data.0.reviewed_by_name', $team->kat->name);
        $this->assertSame(TimesheetDayStatus::Approved, $monday->refresh()->status);
        $this->assertSame($team->katMember->getKey(), $monday->reviewed_by_member_id);
        Notification::assertSentTo($team->jo, TimesheetReviewedNotification::class, function (TimesheetReviewedNotification $notification) use ($team): bool {
            return $notification->approved
                && $notification->dates === ['2026-12-14', '2026-12-15']
                && $notification->reviewerName === $team->kat->name
                && $notification->via($team->jo) === ['database'];
        });
    }

    public function test_approve_fails_for_days_of_people_the_approver_does_not_approve(): void
    {
        // Arrange
        $team = $this->team();
        $joDay = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        $samDay = TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$joDay->getKey(), $samDay->getKey()],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(TimesheetDayStatus::Submitted, $joDay->refresh()->status);
        Notification::assertNothingSent();
    }

    public function test_nobody_approves_their_own_days(): void
    {
        // Arrange
        $team = $this->team();
        $ownDay = TimesheetDay::factory()->forMember($team->ownerMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$ownDay->getKey()],
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_approve_fails_for_days_of_another_organization(): void
    {
        // Arrange
        $team = $this->team();
        $otherDay = TimesheetDay::factory()->onDate('2026-12-14')->create();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$otherDay->getKey()],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(TimesheetDayStatus::Submitted, $otherDay->refresh()->status);
    }

    public function test_return_sends_days_back_with_a_comment_and_emails_the_member(): void
    {
        // Arrange
        $team = $this->team();
        $submitted = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        $approved = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.return', [$team->organization->getKey()]), [
            'day_ids' => [$submitted->getKey(), $approved->getKey()],
            'comment' => '  Please move the kickoff to the Acme project  ',
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $submitted->refresh();
        $this->assertSame(TimesheetDayStatus::Returned, $submitted->status);
        $this->assertSame('Please move the kickoff to the Acme project', $submitted->comment);
        $this->assertSame(TimesheetDayStatus::Returned, $approved->refresh()->status);
        Notification::assertSentTo($team->jo, TimesheetReviewedNotification::class, function (TimesheetReviewedNotification $notification) use ($team): bool {
            return ! $notification->approved
                && $notification->comment === 'Please move the kickoff to the Acme project'
                && $notification->via($team->jo) === ['database', 'mail'];
        });
    }

    public function test_return_fails_without_a_comment(): void
    {
        // Arrange
        $team = $this->team();
        $submitted = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->kat);

        // Act
        $missing = $this->postJson(route('api.v1.timesheet.approvals.return', [$team->organization->getKey()]), [
            'day_ids' => [$submitted->getKey()],
        ]);
        $blank = $this->postJson(route('api.v1.timesheet.approvals.return', [$team->organization->getKey()]), [
            'day_ids' => [$submitted->getKey()],
            'comment' => '   ',
        ]);

        // Assert
        $missing->assertUnprocessable();
        $missing->assertJsonValidationErrors([
            'comment' => 'Add a comment that says what needs fixing. The person gets it by email.',
        ]);
        $blank->assertUnprocessable();
        $blank->assertJsonValidationErrors(['comment']);
        $this->assertSame(TimesheetDayStatus::Submitted, $submitted->refresh()->status);
        Notification::assertNothingSent();
    }

    public function test_reopen_works_without_a_comment(): void
    {
        // Arrange
        $team = $this->team();
        $approved = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$approved->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.0.status', 'returned');
        $response->assertJsonPath('data.0.comment', null);
        Notification::assertSentTo($team->jo, TimesheetReviewedNotification::class, function (TimesheetReviewedNotification $notification): bool {
            return $notification->reopened && $notification->comment === null;
        });
    }

    public function test_reopen_and_return_answer_the_reopen_request(): void
    {
        // Arrange
        $team = $this->team();
        $reopened = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-10')->approved($team->katMember)->reopenRequested()->create();
        $returned = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->reopenRequested()->create();
        Passport::actingAs($team->kat);

        // Act
        $reopenResponse = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$reopened->getKey()],
        ]);
        $returnResponse = $this->postJson(route('api.v1.timesheet.approvals.return', [$team->organization->getKey()]), [
            'day_ids' => [$returned->getKey()],
            'comment' => 'Add the client call',
        ]);

        // Assert
        $reopenResponse->assertOk();
        $reopenResponse->assertJsonPath('data.0.reopen_requested_at', null);
        $reopenResponse->assertJsonPath('data.0.reopen_request_message', null);
        $returnResponse->assertOk();
        $this->assertNull($reopened->refresh()->reopen_requested_at);
        $this->assertNull($reopened->reopen_request_message);
        $this->assertNull($returned->refresh()->reopen_requested_at);
        $this->assertNull($returned->reopen_request_message);
    }

    public function test_approve_clears_a_reopen_request(): void
    {
        // Arrange: an old request left on a day that went back to submitted
        $team = $this->team();
        $day = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->reopenRequested()->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$day->getKey()],
            'comment' => 'ignored',
        ]);

        // Assert
        $response->assertOk();
        $day->refresh();
        $this->assertSame(TimesheetDayStatus::Approved, $day->status);
        $this->assertNull($day->comment);
        $this->assertNull($day->reopen_requested_at);
        $this->assertNull($day->reopen_request_message);
    }

    public function test_index_lists_open_reopen_requests_outside_the_date_range(): void
    {
        // Arrange
        $team = $this->team();
        $old = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-08-03')->approved($team->katMember)->reopenRequested('Wrong project')->create();
        TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-10')->approved($team->ownerMember)->reopenRequested()->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.index', [
            $team->organization->getKey(),
            'status' => 'approved',
            'start' => '2026-10-21',
            'reopen_requested' => 'true',
        ]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $old->getKey());
        $response->assertJsonPath('data.0.reopen_request_message', 'Wrong project');
        $response->assertJsonPath('data.0.reopen_requested_at', '2026-12-16T12:00:00Z');
    }

    public function test_undo_approve_puts_days_back_to_submitted_and_notifies_in_the_app_only(): void
    {
        // Arrange
        $team = $this->team();
        $monday = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        $tuesday = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-15')->create();
        Passport::actingAs($team->kat);
        $this->postJson(route('api.v1.timesheet.approvals.approve', [$team->organization->getKey()]), [
            'day_ids' => [$monday->getKey(), $tuesday->getKey()],
        ])->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(2));

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.undo-approve', [$team->organization->getKey()]), [
            'day_ids' => [$monday->getKey(), $tuesday->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.status', 'submitted');
        $response->assertJsonPath('data.0.reviewed_by_name', null);
        $monday->refresh();
        $this->assertSame(TimesheetDayStatus::Submitted, $monday->status);
        $this->assertNull($monday->reviewed_at);
        $this->assertNull($monday->reviewed_by_member_id);
        Notification::assertSentTo($team->jo, TimesheetApprovalUndoneNotification::class, function (TimesheetApprovalUndoneNotification $notification) use ($team): bool {
            return $notification->dates === ['2026-12-14', '2026-12-15']
                && $notification->title() === $team->kat->name.' undid the approval of 2 days of your timesheet'
                && $notification->via($team->jo) === ['database'];
        });
        Notification::assertNotSentTo($team->jo, TimesheetReviewedNotification::class, function (TimesheetReviewedNotification $notification): bool {
            return ! $notification->approved;
        });
    }

    public function test_undo_approve_skips_old_approvals_and_approvals_of_someone_else(): void
    {
        // Arrange
        $team = $this->team();
        $old = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-10')->approved($team->katMember)->create([
            'reviewed_at' => Carbon::now()->subMinutes(16),
        ]);
        $byOwner = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->ownerMember)->create();
        $submitted = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.undo-approve', [$team->organization->getKey()]), [
            'day_ids' => [$old->getKey(), $byOwner->getKey(), $submitted->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(0, 'data');
        $this->assertSame(TimesheetDayStatus::Approved, $old->refresh()->status);
        $this->assertSame(TimesheetDayStatus::Approved, $byOwner->refresh()->status);
        $this->assertSame(TimesheetDayStatus::Submitted, $submitted->refresh()->status);
        Notification::assertNothingSent();
    }

    public function test_undo_approve_fails_for_days_of_people_the_approver_does_not_approve(): void
    {
        // Arrange
        $team = $this->team();
        $samDay = TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.undo-approve', [$team->organization->getKey()]), [
            'day_ids' => [$samDay->getKey()],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(TimesheetDayStatus::Approved, $samDay->refresh()->status);
    }

    public function test_reopen_reopens_approved_days_and_emails_the_member(): void
    {
        // Arrange
        $team = $this->team();
        $approved = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        $submitted = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-14')->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$approved->getKey(), $submitted->getKey()],
            'comment' => 'Add the client call',
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $approved->getKey());
        $response->assertJsonPath('data.0.status', 'returned');
        $approved->refresh();
        $this->assertSame(TimesheetDayStatus::Returned, $approved->status);
        $this->assertSame('Add the client call', $approved->comment);
        $this->assertSame(TimesheetDayStatus::Submitted, $submitted->refresh()->status);
        Notification::assertSentTo($team->jo, TimesheetReviewedNotification::class, function (TimesheetReviewedNotification $notification) use ($team): bool {
            return $notification->reopened
                && $notification->kind() === 'timesheet_reopened'
                && $notification->dates === ['2026-12-11']
                && $notification->title() === $team->kat->name.' reopened 1 day of your timesheet'
                && $notification->via($team->jo) === ['database', 'mail'];
        });
    }

    public function test_reopen_unlocks_the_time_entries_of_the_day(): void
    {
        // Arrange
        $team = $this->team();
        $approved = TimesheetDay::factory()->forMember($team->joMember)->onDate('2026-12-11')->approved($team->katMember)->create();
        $entry = TimeEntry::factory()->forMember($team->joMember)->create([
            'start' => Carbon::parse('2026-12-11 10:00:00', 'UTC'),
            'end' => Carbon::parse('2026-12-11 11:00:00', 'UTC'),
        ]);
        $timesheetService = app(TimesheetService::class);
        $this->assertTrue($timesheetService->isTimeEntryLocked($entry));
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$approved->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $this->assertFalse($timesheetService->isTimeEntryLocked($entry->refresh()));
    }

    public function test_reopen_fails_for_days_of_people_the_approver_does_not_approve(): void
    {
        // Arrange
        $team = $this->team();
        $samDay = TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-11')->approved($team->ownerMember)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$samDay->getKey()],
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(TimesheetDayStatus::Approved, $samDay->refresh()->status);
        Notification::assertNothingSent();
    }

    public function test_the_owner_can_reopen_days_of_people_without_an_approver(): void
    {
        // Arrange
        $team = $this->team();
        $samDay = TimesheetDay::factory()->forMember($team->samMember)->onDate('2026-12-11')->approved($team->ownerMember)->create();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.approvals.reopen', [$team->organization->getKey()]), [
            'day_ids' => [$samDay->getKey()],
        ]);

        // Assert
        $response->assertOk();
        $this->assertSame(TimesheetDayStatus::Returned, $samDay->refresh()->status);
        Notification::assertSentTo($team->sam, TimesheetReviewedNotification::class);
    }

    public function test_entries_shows_an_approver_the_time_entries_of_their_people(): void
    {
        // Arrange
        $team = $this->team();
        $team->jo->timezone = 'Europe/Vienna';
        $team->jo->save();
        $project = Project::factory()->forOrganization($team->organization)->create(['name' => 'Acme launch']);
        TimeEntry::factory()->forMember($team->joMember)->forProject($project)->startWithDuration(Carbon::parse('2026-12-14 09:00:00', 'Europe/Vienna'), 3600)->create();
        // 00:30 on Tuesday in Vienna, outside the range
        TimeEntry::factory()->forMember($team->joMember)->startWithDuration(Carbon::parse('2026-12-15 00:30:00', 'Europe/Vienna'), 3600)->create();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.entries', [
            $team->organization->getKey(),
            'member_id' => $team->joMember->getKey(),
            'start' => '2026-12-14',
            'end' => '2026-12-14',
        ]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.project_name', 'Acme launch');
        $response->assertJsonPath('data.0.duration', 3600);
        $response->assertJsonMissingPath('data.0.billable_rate');
    }

    public function test_entries_fails_for_people_the_approver_does_not_approve(): void
    {
        // Arrange
        $team = $this->team();
        Passport::actingAs($team->kat);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.approvals.entries', [
            $team->organization->getKey(),
            'member_id' => $team->samMember->getKey(),
            'start' => '2026-12-14',
            'end' => '2026-12-20',
        ]));

        // Assert
        $response->assertForbidden();
    }

    public function test_an_admin_can_set_the_approver_of_a_member(): void
    {
        // Arrange
        $team = $this->team();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->putJson(route('api.v1.members.update', [$team->organization->getKey(), $team->samMember->getKey()]), [
            'timesheet_approver_member_id' => $team->katMember->getKey(),
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.timesheet_approver_member_id', $team->katMember->getKey());
        $this->assertSame($team->katMember->getKey(), $team->samMember->refresh()->timesheet_approver_member_id);
    }

    public function test_an_admin_can_remove_the_approver_of_a_member(): void
    {
        // Arrange
        $team = $this->team();
        Passport::actingAs($team->owner);

        // Act
        $response = $this->putJson(route('api.v1.members.update', [$team->organization->getKey(), $team->joMember->getKey()]), [
            'timesheet_approver_member_id' => null,
        ]);

        // Assert
        $response->assertOk();
        $this->assertNull($team->joMember->refresh()->timesheet_approver_member_id);
    }

    public function test_the_approver_can_not_be_the_member_or_someone_outside_the_organization(): void
    {
        // Arrange
        $team = $this->team();
        $outsider = Member::factory()->create();
        Passport::actingAs($team->owner);

        // Act
        $self = $this->putJson(route('api.v1.members.update', [$team->organization->getKey(), $team->samMember->getKey()]), [
            'timesheet_approver_member_id' => $team->samMember->getKey(),
        ]);
        $other = $this->putJson(route('api.v1.members.update', [$team->organization->getKey(), $team->samMember->getKey()]), [
            'timesheet_approver_member_id' => $outsider->getKey(),
        ]);

        // Assert
        $self->assertStatus(422);
        $self->assertJsonValidationErrors(['timesheet_approver_member_id']);
        $other->assertStatus(422);
        $other->assertJsonValidationErrors(['timesheet_approver_member_id']);
    }

    public function test_an_employee_can_not_set_approvers(): void
    {
        // Arrange
        $team = $this->team();
        Passport::actingAs($team->jo);

        // Act
        $response = $this->putJson(route('api.v1.members.update', [$team->organization->getKey(), $team->joMember->getKey()]), [
            'timesheet_approver_member_id' => null,
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame($team->katMember->getKey(), $team->joMember->refresh()->timesheet_approver_member_id);
    }
}
