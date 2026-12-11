<?php

declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\UtilizationDigestMail;
use App\Models\User;
use App\Service\Dto\Utilization\UtilizationDigestBenchDto;
use App\Service\Dto\Utilization\UtilizationDigestCapDto;
use App\Service\Dto\Utilization\UtilizationDigestDto;
use App\Service\Dto\Utilization\UtilizationDigestPersonDto;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationDigestMail::class)]
class UtilizationDigestMailTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    public function test_mail_renders_the_digest(): void
    {
        // Arrange
        $sam = new UtilizationDigestPersonDto('m1', 'Sam Carter', 'Designer', 'Creative', 80, 40 * self::HOUR, 10 * self::HOUR, 25, -55, true);
        $alex = new UtilizationDigestPersonDto('m2', 'Alex Kim', null, null, null, 40 * self::HOUR, 30 * self::HOUR, 75, null, false);
        $digest = new UtilizationDigestDto(
            organizationName: 'Acme',
            weekStart: '2026-12-07',
            weekEnd: '2026-12-13',
            benchStart: '2026-12-14',
            benchEnd: '2027-01-10',
            month: '2026-12',
            teamCapacitySeconds: 80 * self::HOUR,
            teamBillableSeconds: 40 * self::HOUR,
            teamUtilization: 50,
            teamTarget: 80,
            people: [$alex, $sam],
            underTarget: [$sam],
            bench: [new UtilizationDigestBenchDto('m1', 'Sam Carter', 80, 160 * self::HOUR, 16 * self::HOUR, 10)],
            caps: [new UtilizationDigestCapDto('m3', 'Robin Crew', 10 * self::HOUR, 'month', 12 * self::HOUR, 120, true)],
        );
        $mail = new UtilizationDigestMail($digest, User::factory()->create());

        // Act
        $rendered = $mail->render();

        // Assert
        $this->assertStringContainsString('Weekly utilization', $rendered);
        $this->assertStringContainsString('Acme, week of Dec 7', $rendered);
        $this->assertStringContainsString('Dec 13, 2026', $rendered);
        $this->assertStringContainsString('50%', $rendered);
        $this->assertStringContainsString('Sam Carter', $rendered);
        $this->assertStringContainsString('Alex Kim', $rendered);
        $this->assertStringContainsString('Sam Carter: 25% utilized, target 80%', $rendered);
        $this->assertStringContainsString('Sam Carter: 16.0 h billable planned of 160.0 h capacity (10%, target 80%)', $rendered);
        $this->assertStringContainsString('Robin Crew: 12.0 h of 10.0 h per month (120%, over the cap)', $rendered);
        $this->assertStringContainsString('/reporting/utilization', $rendered);
        $this->assertStringNotContainsString('utilisation', $rendered);
    }

    public function test_subject_names_the_organization_and_the_week(): void
    {
        // Arrange
        $digest = new UtilizationDigestDto('Acme', '2026-12-07', '2026-12-13', '2026-12-14', '2027-01-10', '2026-12', 0, 0, null, null, [], [], [], []);
        $mail = new UtilizationDigestMail($digest, User::factory()->create());

        // Act
        $mail->build();

        // Assert
        $this->assertSame('Weekly utilization for Acme: Dec 7 – Dec 13, 2026', $mail->subject);
        $this->assertTrue($digest->isEmpty());
    }
}
