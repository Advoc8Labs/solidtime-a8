<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Timesheet;

use App\Console\Commands\Timesheet\TimesheetSendRemindersCommand;
use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimesheetDay;
use App\Models\User;
use App\Notifications\Timesheet\TimesheetApprovalReminderNotification;
use App\Notifications\Timesheet\TimesheetSubmitReminderNotification;
use App\Service\Timesheet\TimesheetService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(TimesheetSendRemindersCommand::class)]
#[UsesClass(TimesheetService::class)]
class TimesheetSendRemindersCommandTest extends TestCaseWithDatabase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return object{organization: Organization, approver: User, approverMember: Member, member: User, memberMember: Member}
     */
    private function team(string $timezone = 'UTC'): object
    {
        $organization = Organization::factory()->create();
        $approver = User::factory()->create(['timezone' => $timezone]);
        $approverMember = Member::factory()->forUser($approver)->forOrganization($organization)->role(Role::Manager)->create();
        $member = User::factory()->create(['timezone' => $timezone]);
        $memberMember = Member::factory()->forUser($member)->forOrganization($organization)->role(Role::Employee)->create([
            'timesheet_approver_member_id' => $approverMember->getKey(),
        ]);

        return (object) [
            'organization' => $organization,
            'approver' => $approver,
            'approverMember' => $approverMember,
            'member' => $member,
            'memberMember' => $memberMember,
        ];
    }

    public function test_friday_afternoon_reminds_members_about_unsubmitted_days_of_this_week(): void
    {
        // Arrange
        Carbon::setTestNow(Carbon::parse('2026-12-18 16:05:00', 'UTC'));
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-14')->create();
        $noApprover = User::factory()->create(['timezone' => 'UTC']);
        Member::factory()->forUser($noApprover)->forOrganization($team->organization)->role(Role::Employee)->create();

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders');

        // Assert
        $this->assertSame(Command::SUCCESS, $exitCode);
        Notification::assertSentTo($team->member, TimesheetSubmitReminderNotification::class,
            fn (TimesheetSubmitReminderNotification $notification): bool => $notification->dates === ['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18']);
        Notification::assertNotSentTo($noApprover, TimesheetSubmitReminderNotification::class);
        Notification::assertNothingSentTo($team->approver);
    }

    public function test_friday_reminder_follows_the_timezone_of_the_member(): void
    {
        // Arrange: 16:05 UTC is 17:05 in Vienna, so it is not the reminder hour there
        Carbon::setTestNow(Carbon::parse('2026-12-18 16:05:00', 'UTC'));
        $team = $this->team('Europe/Vienna');

        // Act
        $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders');

        // Assert
        Notification::assertNothingSent();
    }

    public function test_no_submit_reminder_when_the_whole_week_is_submitted(): void
    {
        // Arrange
        Carbon::setTestNow(Carbon::parse('2026-12-18 16:05:00', 'UTC'));
        $team = $this->team();
        foreach (['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'] as $date) {
            TimesheetDay::factory()->forMember($team->memberMember)->onDate($date)->create();
        }
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-18')->approved($team->approverMember)->create();

        // Act
        $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders');

        // Assert
        Notification::assertNothingSent();
    }

    public function test_monday_morning_reminds_members_about_last_week_and_approvers_about_pending_days(): void
    {
        // Arrange
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:10:00', 'UTC'));
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-14')->create();
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-15')->returned('Fix the project')->create();

        // Act
        $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders');

        // Assert
        Notification::assertSentTo($team->member, TimesheetSubmitReminderNotification::class,
            fn (TimesheetSubmitReminderNotification $notification): bool => $notification->dates === ['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18']);
        Notification::assertSentTo($team->approver, TimesheetApprovalReminderNotification::class,
            fn (TimesheetApprovalReminderNotification $notification): bool => $notification->dayCount === 1 && $notification->memberCount === 1);
    }

    public function test_dry_run_sends_nothing(): void
    {
        // Arrange
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:10:00', 'UTC'));
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-14')->create();

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders', ['--dry-run' => true]);

        // Assert
        $this->assertSame(Command::SUCCESS, $exitCode);
        Notification::assertNothingSent();
    }

    public function test_nothing_is_sent_outside_the_reminder_hours(): void
    {
        // Arrange
        Carbon::setTestNow(Carbon::parse('2026-12-16 16:05:00', 'UTC'));
        $team = $this->team();
        TimesheetDay::factory()->forMember($team->memberMember)->onDate('2026-12-14')->create();

        // Act
        $this->withoutMockingConsoleOutput()->artisan('timesheet:send-reminders');

        // Assert
        Notification::assertNothingSent();
    }
}
