<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Enums\TimesheetDayStatus;
use App\Exceptions\Api\TimesheetDayHasRunningTimeEntryApiException;
use App\Exceptions\Api\TimesheetDayLockedApiException;
use App\Http\Controllers\Api\V1\Timesheet\TimesheetController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\TimesheetDay;
use App\Models\User;
use App\Notifications\Timesheet\TimesheetReopenRequestedNotification;
use App\Notifications\Timesheet\TimesheetSubmittedNotification;
use App\Notifications\Timesheet\TimesheetWithdrawnNotification;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(TimesheetController::class)]
#[UsesClass(TimesheetService::class)]
class TimesheetEndpointTest extends ApiEndpointTestAbstract
{
    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday; the week starts on Monday 2026-12-14
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'UTC'));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An employee in New York whose timesheet the owner approves
     *
     * @return object{user: User, member: Member, ownerMember: Member, organization: Organization, owner: User}
     */
    private function employeeWithApprover(): object
    {
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->timezone = 'America/New_York';
        $data->user->save();
        $data->member->timesheet_approver_member_id = $data->ownerMember->getKey();
        $data->member->save();

        return $data;
    }

    public function test_submit_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_submit_stores_days_with_tracked_time_in_the_member_timezone_and_notifies_the_approver(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        // 23:00 on Monday in New York is Tuesday 04:00 UTC: it belongs to Monday
        TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 23:00:00', 'America/New_York'), 3600)->create();
        TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 09:00:00', 'America/New_York'), 2 * 3600)->create();
        // Breaks do not count
        TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 12:00:00', 'America/New_York'), 1800)->create(['type' => 'break']);
        TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-15 09:00:00', 'America/New_York'), 3600)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.approver_member_id', $data->ownerMember->getKey());
        $response->assertJsonPath('data.approver_name', $data->owner->name);
        $response->assertJsonCount(2, 'data.days');
        $response->assertJsonPath('data.days.0.date', '2026-12-14');
        $response->assertJsonPath('data.days.0.status', 'submitted');
        $response->assertJsonPath('data.days.0.tracked_seconds', 3 * 3600);
        $response->assertJsonPath('data.days.1.tracked_seconds', 3600);
        Notification::assertSentTo($data->owner, TimesheetSubmittedNotification::class, function (TimesheetSubmittedNotification $notification) use ($data): bool {
            return $notification->dates === ['2026-12-14', '2026-12-15']
                && $notification->trackedSeconds === 4 * 3600
                && $notification->memberName === $data->user->name
                && $notification->organizationId === $data->organization->getKey();
        });
    }

    public function test_submit_without_approver_notifies_nobody(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.approver_member_id', null);
        $this->assertSame(1, TimesheetDay::query()->where('member_id', $data->member->getKey())->count());
        Notification::assertNothingSent();
    }

    public function test_submit_leaves_approved_days_and_resubmits_returned_days(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $approved = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        $returned = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->returned('Fix the project', $data->ownerMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
        ]);

        // Assert
        $response->assertOk();
        $this->assertSame(TimesheetDayStatus::Approved, $approved->refresh()->status);
        $returned->refresh();
        $this->assertSame(TimesheetDayStatus::Submitted, $returned->status);
        $this->assertNull($returned->comment);
        $this->assertNull($returned->reviewed_at);
        Notification::assertSentTo($data->owner, TimesheetSubmittedNotification::class, fn (TimesheetSubmittedNotification $notification): bool => $notification->dates === ['2026-12-15']);
    }

    public function test_submit_fails_when_a_timer_runs_on_the_day(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimeEntry::factory()->forMember($data->member)->start(Carbon::parse('2026-12-16 08:00:00', 'America/New_York'))->create(['end' => null]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-15', '2026-12-16'],
        ]);

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', TimesheetDayHasRunningTimeEntryApiException::KEY);
        $this->assertSame(0, TimesheetDay::query()->count());
    }

    public function test_submit_rejects_days_more_than_a_week_ahead(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-30'],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['dates.0']);
    }

    public function test_withdraw_takes_back_submitted_days_but_not_approved_ones(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.withdraw', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data.days');
        $response->assertJsonPath('data.days.0.date', '2026-12-14');
        $response->assertJsonPath('data.days.0.status', 'approved');
    }

    public function test_withdraw_notifies_the_approver_in_the_app_only(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.withdraw', [$data->organization->getKey()]), [
            'dates' => ['2026-12-15'],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(0, 'data.days');
        $this->assertSame(['2026-12-14'], TimesheetDay::query()->where('member_id', $data->member->getKey())->get()
            ->map(fn (TimesheetDay $day): string => $day->date->toDateString())->all());
        Notification::assertSentTo($data->owner, TimesheetWithdrawnNotification::class, function (TimesheetWithdrawnNotification $notification) use ($data): bool {
            return $notification->dates === ['2026-12-15']
                && $notification->memberName === $data->user->name
                && $notification->via($data->owner) === ['database'];
        });
    }

    public function test_withdraw_notifies_nobody_when_no_day_was_submitted(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.withdraw', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
        ]);

        // Assert
        $response->assertOk();
        Notification::assertNothingSent();
    }

    public function test_request_reopen_asks_the_approver_about_the_approved_days(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $approved = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
            'message' => '  Forgot the client call  ',
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.days.0.status', 'approved');
        $this->assertSame(TimesheetDayStatus::Approved, $approved->refresh()->status);
        Notification::assertSentTo($data->owner, TimesheetReopenRequestedNotification::class, function (TimesheetReopenRequestedNotification $notification) use ($data): bool {
            return $notification->dates === ['2026-12-14']
                && $notification->message === 'Forgot the client call'
                && $notification->via($data->owner) === ['database', 'mail'];
        });
    }

    public function test_request_reopen_marks_the_approved_days_with_the_request_and_message(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $approved = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        $submitted = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
            'message' => '  Forgot the client call  ',
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.days.0.reopen_request_message', 'Forgot the client call');
        $response->assertJsonPath('data.days.0.reopen_requested_at', '2026-12-16T12:00:00Z');
        $response->assertJsonPath('data.days.1.reopen_requested_at', null);
        $approved->refresh();
        $this->assertSame(TimesheetDayStatus::Approved, $approved->status);
        $this->assertTrue(Carbon::now()->equalTo($approved->reopen_requested_at));
        $this->assertSame('Forgot the client call', $approved->reopen_request_message);
        $this->assertNull($submitted->refresh()->reopen_requested_at);
        Notification::assertSentTo($data->owner, TimesheetReopenRequestedNotification::class, function (TimesheetReopenRequestedNotification $notification) use ($data): bool {
            return $notification->path() === '/approvals?tab=approved&member='.$data->member->getKey();
        });
    }

    public function test_request_reopen_without_a_message_replaces_an_older_message(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $approved = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->reopenRequested('Old reason')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertOk();
        $approved->refresh();
        $this->assertNotNull($approved->reopen_requested_at);
        $this->assertNull($approved->reopen_request_message);
    }

    public function test_submit_clears_an_old_reopen_request_of_a_returned_day(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $returned = TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->returned()->reopenRequested()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.submit', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertOk();
        $returned->refresh();
        $this->assertSame(TimesheetDayStatus::Submitted, $returned->status);
        $this->assertNull($returned->reopen_requested_at);
        $this->assertNull($returned->reopen_request_message);
    }

    public function test_request_reopen_goes_to_the_owner_when_the_member_has_no_approver(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertOk();
        Notification::assertSentTo($data->owner, TimesheetReopenRequestedNotification::class);
    }

    public function test_request_reopen_fails_when_none_of_the_days_is_approved(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14', '2026-12-15'],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['dates']);
        Notification::assertNothingSent();
    }

    public function test_request_reopen_fails_without_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.timesheet.request-reopen', [$data->organization->getKey()]), [
            'dates' => ['2026-12-14'],
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_index_returns_only_own_days_in_the_range(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-13')->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->returned('Wrong project', $data->ownerMember)->create();
        TimesheetDay::factory()->forMember($data->ownerMember)->onDate('2026-12-15')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.days', [
            $data->organization->getKey(),
            'start' => '2026-12-14',
            'end' => '2026-12-20',
        ]));

        // Assert
        $response->assertOk();
        $response->assertJsonCount(1, 'data.days');
        $response->assertJsonPath('data.days.0.status', 'returned');
        $response->assertJsonPath('data.days.0.comment', 'Wrong project');
        $response->assertJsonPath('data.days.0.reviewed_by_name', $data->owner->name);
    }

    public function test_index_rejects_ranges_longer_than_62_days(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.days', [
            $data->organization->getKey(),
            'start' => '2026-01-01',
            'end' => '2026-12-31',
        ]));

        // Assert
        $response->assertStatus(422);
    }

    public function test_summary_counts_days_waiting_for_the_approver(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-15')->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-11')->approved()->create();
        Passport::actingAs($data->owner);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.summary', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.is_approver', true);
        $response->assertJsonPath('data.can_approve_all', true);
        $response->assertJsonPath('data.pending_review_count', 2);
        $response->assertJsonPath('data.approver_name', null);
    }

    public function test_summary_of_an_employee_shows_the_approver_and_nothing_to_review(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.timesheet.summary', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.approver_name', $data->owner->name);
        $response->assertJsonPath('data.is_approver', false);
        $response->assertJsonPath('data.can_approve_all', false);
        $response->assertJsonPath('data.pending_review_count', 0);
    }

    public function test_time_entries_can_not_be_created_on_a_submitted_day(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-entries.store', [$data->organization->getKey()]), [
            'member_id' => $data->member->getKey(),
            'start' => Carbon::parse('2026-12-14 10:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
            'end' => Carbon::parse('2026-12-14 11:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
            'billable' => false,
        ]);

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', TimesheetDayLockedApiException::KEY);
    }

    public function test_time_entries_can_be_created_on_a_returned_day_and_on_draft_days(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->returned()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.time-entries.store', [$data->organization->getKey()]), [
            'member_id' => $data->member->getKey(),
            'start' => Carbon::parse('2026-12-14 10:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
            'end' => Carbon::parse('2026-12-14 11:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
            'billable' => false,
        ]);

        // Assert
        $response->assertCreated();
    }

    public function test_time_entries_on_an_approved_day_can_not_be_changed_even_by_the_owner(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $entry = TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 10:00:00', 'America/New_York'), 3600)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->approved($data->ownerMember)->create();
        Passport::actingAs($data->owner);

        // Act
        $response = $this->putJson(route('api.v1.time-entries.update', [$data->organization->getKey(), $entry->getKey()]), [
            'description' => 'Changed',
        ]);

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', TimesheetDayLockedApiException::KEY);
        $this->assertNotSame('Changed', $entry->refresh()->description);
    }

    public function test_time_entries_can_not_be_moved_into_a_submitted_day(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $entry = TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-16 10:00:00', 'America/New_York'), 3600)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.time-entries.update', [$data->organization->getKey(), $entry->getKey()]), [
            'start' => Carbon::parse('2026-12-14 10:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
            'end' => Carbon::parse('2026-12-14 11:00:00', 'America/New_York')->utc()->toIso8601ZuluString(),
        ]);

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', TimesheetDayLockedApiException::KEY);
    }

    public function test_time_entries_on_a_submitted_day_can_not_be_deleted(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $entry = TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 10:00:00', 'America/New_York'), 3600)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.time-entries.destroy', [$data->organization->getKey(), $entry->getKey()]));

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', TimesheetDayLockedApiException::KEY);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $entry->getKey()]);
    }

    public function test_bulk_update_and_bulk_delete_skip_entries_on_locked_days(): void
    {
        // Arrange
        $data = $this->employeeWithApprover();
        $locked = TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-14 10:00:00', 'America/New_York'), 3600)->create();
        $open = TimeEntry::factory()->forMember($data->member)->startWithDuration(Carbon::parse('2026-12-15 10:00:00', 'America/New_York'), 3600)->create();
        TimesheetDay::factory()->forMember($data->member)->onDate('2026-12-14')->create();
        Passport::actingAs($data->user);

        // Act
        $update = $this->patchJson(route('api.v1.time-entries.update-multiple', [$data->organization->getKey()]), [
            'ids' => [$locked->getKey(), $open->getKey()],
            'changes' => ['description' => 'Bulk'],
        ]);
        $delete = $this->deleteJson(route('api.v1.time-entries.destroy-multiple', [
            $data->organization->getKey(),
            'ids' => [$locked->getKey(), $open->getKey()],
        ]));

        // Assert
        $update->assertOk();
        $update->assertJsonPath('success', [$open->getKey()]);
        $update->assertJsonPath('error', [$locked->getKey()]);
        $delete->assertOk();
        $delete->assertJsonPath('success', [$open->getKey()]);
        $delete->assertJsonPath('error', [$locked->getKey()]);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $locked->getKey()]);
    }
}
