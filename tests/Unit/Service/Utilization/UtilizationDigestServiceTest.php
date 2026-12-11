<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Utilization;

use App\Enums\ContractCapPeriod;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectAllocation;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Dto\Utilization\UtilizationDigestDto;
use App\Service\Dto\Utilization\UtilizationDigestPersonDto;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use App\Service\Utilization\UtilizationDigestService;
use App\Service\Utilization\UtilizationService;
use App\Service\Utilization\UtilizationTargetService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(UtilizationDigestService::class)]
#[CoversClass(UtilizationService::class)]
#[UsesClass(UtilizationTargetService::class)]
#[UsesClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class UtilizationDigestServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        // A monday: last week is 2026-12-07 to 2026-12-13, the bench weeks are 2026-12-14 to 2027-01-10
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:15:00', 'UTC'));
        $this->organization = Organization::factory()->create(['name' => 'Acme']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(string $name, array $attributes = [], bool $placeholder = false): Member
    {
        $user = User::factory()->create(['timezone' => 'UTC', 'name' => $name, 'is_placeholder' => $placeholder]);

        return Member::factory()->forOrganization($this->organization)->forUser($user)->create([
            'weekly_capacity' => 40 * self::HOUR,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function project(array $attributes = []): Project
    {
        return Project::factory()->forOrganization($this->organization)->create([
            'is_billable' => true,
            'is_internal' => false,
            ...$attributes,
        ]);
    }

    private function entry(Member $member, string $start, int $seconds, Project $project, bool $billable = true): void
    {
        TimeEntry::factory()->forMember($member)
            ->startWithDuration(Carbon::parse($start, 'UTC'), $seconds)
            ->state(['billable' => $billable])
            ->forProject($project)
            ->create();
    }

    private function digest(Member $viewer): UtilizationDigestDto
    {
        return app(UtilizationDigestService::class)->digest($this->organization, $viewer, Carbon::now('UTC'));
    }

    /**
     * @param  list<UtilizationDigestPersonDto>  $people
     * @return list<string>
     */
    private function names(array $people): array
    {
        return array_map(fn (UtilizationDigestPersonDto $person): string => $person->name, $people);
    }

    public function test_last_week_utilization_under_target_bench_and_caps(): void
    {
        // Arrange
        $billable = $this->project();
        $internal = $this->project(['is_internal' => true]);
        $sam = $this->person('Sam', ['utilization_target' => 80]);
        $alex = $this->person('Alex', ['utilization_target' => 50]);
        $kim = $this->person('Kim', ['contract_cap_seconds' => 10 * self::HOUR, 'contract_cap_period' => ContractCapPeriod::Month]);
        $this->person('Placeholder', ['utilization_target' => 80], true);

        $this->entry($sam, '2026-12-08 09:00:00', 10 * self::HOUR, $billable);
        $this->entry($alex, '2026-12-09 09:00:00', 20 * self::HOUR, $billable);
        $this->entry($alex, '2026-12-10 09:00:00', 10 * self::HOUR, $internal);
        // Before last week: not in last week's figures, but counts for the contract cap of the month
        $this->entry($kim, '2026-12-01 09:00:00', 12 * self::HOUR, $billable, false);
        ProjectAllocation::factory()->forProject($billable)->forMember($alex)
            ->withWeeks(Carbon::parse('2026-12-14', 'UTC'), 4, 20 * self::HOUR)
            ->create();

        // Act
        $digest = $this->digest($sam);

        // Assert
        $this->assertSame('Acme', $digest->organizationName);
        $this->assertSame('2026-12-07', $digest->weekStart);
        $this->assertSame('2026-12-13', $digest->weekEnd);
        $this->assertSame('2026-12-14', $digest->benchStart);
        $this->assertSame('2027-01-10', $digest->benchEnd);
        $this->assertSame('2026-12', $digest->month);

        $this->assertSame(['Alex', 'Kim', 'Sam'], $this->names($digest->people));
        $byName = [];
        foreach ($digest->people as $person) {
            $byName[$person->name] = $person;
        }
        $this->assertSame(40 * self::HOUR, $byName['Sam']->capacitySeconds);
        $this->assertSame(10 * self::HOUR, $byName['Sam']->billableSeconds);
        $this->assertSame(25, $byName['Sam']->utilization);
        $this->assertSame(-55, $byName['Sam']->variance);
        $this->assertTrue($byName['Sam']->isUnderTarget);
        $this->assertSame(20 * self::HOUR, $byName['Alex']->billableSeconds);
        $this->assertSame(50, $byName['Alex']->utilization);
        $this->assertSame(0, $byName['Alex']->variance);
        $this->assertFalse($byName['Alex']->isUnderTarget);
        $this->assertSame(0, $byName['Kim']->utilization);
        $this->assertNull($byName['Kim']->variance);
        $this->assertFalse($byName['Kim']->isUnderTarget);

        $this->assertSame(['Sam'], $this->names($digest->underTarget));

        $this->assertCount(1, $digest->bench);
        $this->assertSame('Sam', $digest->bench[0]->name);
        $this->assertSame(0, $digest->bench[0]->plannedUtilization);
        $this->assertSame(160 * self::HOUR, $digest->bench[0]->capacitySeconds);

        $this->assertCount(1, $digest->caps);
        $this->assertSame('Kim', $digest->caps[0]->name);
        $this->assertSame(12 * self::HOUR, $digest->caps[0]->usedSeconds);
        $this->assertSame(120, $digest->caps[0]->usedPercent);
        $this->assertTrue($digest->caps[0]->isOver);
        $this->assertSame('month', $digest->caps[0]->period);

        $this->assertSame(120 * self::HOUR, $digest->teamCapacitySeconds);
        $this->assertSame(30 * self::HOUR, $digest->teamBillableSeconds);
        $this->assertSame(25, $digest->teamUtilization);
        // (40 h × 80% + 40 h × 50%) ÷ 80 h
        $this->assertSame(65, $digest->teamTarget);
        $this->assertFalse($digest->isEmpty());
    }

    public function test_tentative_and_internal_plan_lines_do_not_count_against_the_bench(): void
    {
        // Arrange
        $billable = $this->project();
        $internal = $this->project(['is_internal' => true]);
        $sam = $this->person('Sam', ['utilization_target' => 50]);
        ProjectAllocation::factory()->forProject($billable)->forMember($sam)
            ->withWeeks(Carbon::parse('2026-12-14', 'UTC'), 4, 40 * self::HOUR)
            ->tentative()
            ->create();
        ProjectAllocation::factory()->forProject($internal)->forMember($sam)
            ->withWeeks(Carbon::parse('2026-12-14', 'UTC'), 4, 40 * self::HOUR)
            ->create();

        // Act
        $digest = $this->digest($sam);

        // Assert
        $this->assertCount(1, $digest->bench);
        $this->assertSame(0, $digest->bench[0]->plannedBillableSeconds);
    }
}
