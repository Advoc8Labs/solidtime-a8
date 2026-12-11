<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Utilization;

use App\Console\Commands\Utilization\UtilizationSendDigestCommand;
use App\Enums\Role;
use App\Mail\UtilizationDigestMail;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Service\Utilization\UtilizationDigestService;
use App\Service\Utilization\UtilizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationSendDigestCommand::class)]
#[UsesClass(UtilizationDigestService::class)]
#[UsesClass(UtilizationService::class)]
#[UsesClass(UtilizationDigestMail::class)]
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

    private function organization(bool $digestEnabled, string $ownerTimezone = 'UTC'): Organization
    {
        $owner = User::factory()->create(['timezone' => $ownerTimezone]);
        $organization = Organization::factory()->withOwner($owner)->create([
            'utilization_digest_enabled' => $digestEnabled,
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

    public function test_sends_on_monday_at_eight_in_the_timezone_of_the_owner(): void
    {
        // Arrange: 08:15 UTC is 03:15 in New York
        $organization = $this->organization(true, 'America/New_York');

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

    public function test_does_not_send_on_other_days_or_hours_without_force(): void
    {
        // Arrange
        $this->organization(true);

        // Act: tuesday 08:15 and monday 09:00
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:15:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'UTC'));
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest');

        // Assert
        Mail::assertNothingOutgoing();

        // Act
        $this->withoutMockingConsoleOutput()->artisan('utilization:send-digest --force');

        // Assert
        Mail::assertQueued(UtilizationDigestMail::class, 1);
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
    }
}
