<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Utilization;

use App\Console\Commands\Utilization\UtilizationSendDigestCommand;
use App\Enums\Role;
use App\Mail\UtilizationDigestMail;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Models\UtilizationDigestDelivery;
use App\Service\Utilization\UtilizationDigestService;
use App\Service\Utilization\UtilizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationSendDigestCommand::class)]
#[UsesClass(UtilizationDigestService::class)]
#[UsesClass(UtilizationService::class)]
#[UsesClass(UtilizationDigestMail::class)]
#[UsesClass(UtilizationDigestDelivery::class)]
class UtilizationSendDigestCommandTest extends TestCaseWithDatabase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A monday, 08:15 UTC
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:15:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function organization(bool $digestEnabled, string $timezone = 'UTC', string $ownerTimezone = 'UTC'): Organization
    {
        $owner = User::factory()->create(['timezone' => $ownerTimezone]);
        $organization = Organization::factory()->withOwner($owner)->create([
            'utilization_digest_enabled' => $digestEnabled,
            'timezone' => $timezone,
        ]);
        Member::factory()->forOrganization($organization)->forUser($owner)->role(Role::Owner)->create([
            'weekly_capacity' => 40 * 3600,
            'utilization_target' => 80,
        ]);

        return $organization;
    }

    private function member(Organization $organization, Role $role, bool $placeholder = false): User
    {
        $user = User::factory()->create(['is_placeholder' => $placeholder]);
        Member::factory()->forOrganization($organization)->forUser($user)->role($role)->create([
            'weekly_capacity' => 40 * 3600,
        ]);

        return $user;
    }

    public function test_sends_the_digest_to_owners_and_admins_of_organizations_that_turned_it_on(): void
    {
        // Arrange
        $organization = $this->organization(true);
        $admin = $this->member($organization, Role::Admin);
        $manager = $this->member($organization, Role::Manager);
        $employee = $this->member($organization, Role::Employee);
        $otherOrganization = $this->organization(false);
        $otherAdmin = $this->member($otherOrganization, Role::Admin);

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        $this->assertSame(Command::SUCCESS, $exitCode);
        Mail::assertQueued(UtilizationDigestMail::class, 2);
        Mail::assertQueued(UtilizationDigestMail::class, fn (UtilizationDigestMail $mail): bool => $mail->hasTo($organization->owner->email)
            && $mail->user->is($organization->owner)
            && $mail->digest->organizationName === $organization->name);
        Mail::assertQueued(UtilizationDigestMail::class, fn (UtilizationDigestMail $mail): bool => $mail->hasTo($admin->email));
        foreach ([$manager, $employee, $otherAdmin, $otherOrganization->owner] as $user) {
            Mail::assertNotQueued(UtilizationDigestMail::class, fn (UtilizationDigestMail $mail): bool => $mail->hasTo($user->email));
        }
    }

    public function test_does_not_send_to_placeholder_admins(): void
    {
        // Arrange
        $organization = $this->organization(true);
        $placeholder = $this->member($organization, Role::Admin, true);

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 1);
        Mail::assertNotQueued(UtilizationDigestMail::class, fn (UtilizationDigestMail $mail): bool => $mail->hasTo($placeholder->email));
    }

    public function test_sends_on_monday_at_eight_in_the_organization_timezone_not_the_owner_timezone(): void
    {
        // Arrange: 08:15 UTC is 03:15 in New York and 09:15 in Berlin (the owner)
        $organization = $this->organization(true, 'America/New_York', 'Europe/Berlin');

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertNothingOutgoing();

        // Act: 13:15 UTC is 08:15 in New York
        Carbon::setTestNow(Carbon::parse('2026-12-14 13:15:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, fn (UtilizationDigestMail $mail): bool => $mail->hasTo($organization->owner->email)
            && $mail->digest->weekStart === '2026-12-07'
            && $mail->digest->weekEnd === '2026-12-13');
    }

    public function test_new_organizations_use_new_york_time(): void
    {
        // Arrange
        $owner = User::factory()->create(['timezone' => 'UTC']);
        $organization = Organization::factory()->withOwner($owner)->create();

        // Assert
        $this->assertSame('America/New_York', $organization->refresh()->timezone);
    }

    public function test_does_not_send_on_other_days_or_before_eight_without_force(): void
    {
        // Arrange
        $this->organization(true);

        // Act: tuesday 08:15 and monday 07:59
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:15:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
        Carbon::setTestNow(Carbon::parse('2026-12-14 07:59:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertNothingOutgoing();

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest --force');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 1);
    }

    public function test_catches_up_later_on_monday_when_the_eight_o_clock_run_was_missed(): void
    {
        // Arrange
        $this->organization(true);
        Carbon::setTestNow(Carbon::parse('2026-12-14 11:00:00', 'UTC'));

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 1);
    }

    public function test_repeated_and_forced_runs_in_the_same_week_do_not_resend(): void
    {
        // Arrange
        $organization = $this->organization(true);
        $this->member($organization, Role::Admin);

        // Act: the 08:00 run, a repeated run, the 09:00 run and a manual forced run
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
        Carbon::setTestNow(Carbon::parse('2026-12-16 15:00:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest --force');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 2);
        $delivery = UtilizationDigestDelivery::query()->whereBelongsTo($organization, 'organization')->sole();
        $this->assertSame('2026-12-14', $delivery->period_start->toDateString());
        $this->assertSame(2, $delivery->recipient_count);
        $this->assertTrue($delivery->sent_at->equalTo(Carbon::parse('2026-12-14 08:15:00', 'UTC')));

        // Act: the next monday
        Carbon::setTestNow(Carbon::parse('2026-12-21 08:05:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 4);
        $this->assertSame(2, UtilizationDigestDelivery::query()->whereBelongsTo($organization, 'organization')->count());
    }

    public function test_does_not_send_when_another_run_already_claimed_the_week(): void
    {
        // Arrange
        $organization = $this->organization(true);
        UtilizationDigestDelivery::query()->insert([
            'id' => (new UtilizationDigestDelivery)->newUniqueId(),
            'organization_id' => $organization->getKey(),
            'period_start' => '2026-12-14',
            'sent_at' => Carbon::now(),
            'recipient_count' => 1,
        ]);

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertNothingOutgoing();
        $this->assertStringContainsString('Already sent', Artisan::output());
    }

    public function test_releases_the_week_when_queuing_fails_so_the_next_run_retries(): void
    {
        // Arrange
        $organization = $this->organization(true);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('queue down'));

        // Act
        try {
            $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
            $this->fail('The exception should not be swallowed');
        } catch (RuntimeException $exception) {
            $this->assertSame('queue down', $exception->getMessage());
        }

        // Assert
        $this->assertFalse(UtilizationDigestDelivery::query()->whereBelongsTo($organization, 'organization')->exists());
    }

    public function test_dry_run_does_not_send(): void
    {
        // Arrange
        $organization = $this->organization(true);

        // Act
        $exitCode = $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest --dry-run');

        // Assert
        $this->assertSame(Command::SUCCESS, $exitCode);
        Mail::assertNothingOutgoing();
        $this->assertStringContainsString($organization->owner->email, Artisan::output());
        $this->assertFalse(UtilizationDigestDelivery::query()->exists());

        // Act: a dry run does not use up the week
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 1);
    }
}
