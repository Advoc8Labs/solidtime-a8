<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Enums\EmploymentType;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\OrganizationHoliday;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class CapacityServiceMonthTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private CapacityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(CapacityService::class);
    }

    public function test_capacity_of_a_month_counts_the_working_days_in_the_month(): void
    {
        // Arrange
        $member = Member::factory()->create();

        // Act
        $capacities = $this->service->capacitiesByMonth([$member], ['2026-11', '2026-12']);

        // Assert
        // November 2026 has 21 weekdays, December 2026 has 23, 8 hours each
        $this->assertSame(168 * self::HOUR, $capacities[$member->getKey()]['2026-11']);
        $this->assertSame(184 * self::HOUR, $capacities[$member->getKey()]['2026-12']);
    }

    public function test_leave_and_holidays_reduce_the_capacity_of_fte_members(): void
    {
        // Arrange
        $member = Member::factory()->create(['employment_type' => EmploymentType::Fte]);
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-05'), Carbon::parse('2026-12-11'))
            ->create();
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-25'))->create();
        // A holiday on a weekend does not change anything
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-26'))->create();

        // Act
        $capacities = $this->service->capacitiesByMonth([$member], ['2026-12']);

        // Assert
        // 23 weekdays, minus 5 days of leave (monday to friday) and one holiday
        $this->assertSame(17 * 8 * self::HOUR, $capacities[$member->getKey()]['2026-12']);
    }

    public function test_capacity_to_date_counts_the_days_up_to_and_including_the_last_day(): void
    {
        // Arrange
        $member = Member::factory()->create(['employment_type' => EmploymentType::Fte]);
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-07'), Carbon::parse('2026-12-07'))
            ->create();
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-22'))
            ->create();
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-16'))->create();

        // Act
        $toDate = $this->service->capacitiesByMonth([$member], ['2026-11', '2026-12', '2027-01'], '2026-12-16');

        // Assert
        // Months before the last day are whole, months after it have no capacity
        $this->assertSame(168 * self::HOUR, $toDate[$member->getKey()]['2026-11']);
        $this->assertSame(0, $toDate[$member->getKey()]['2027-01']);
        // 12 weekdays from the 1st to the 16th, minus one day of leave and the holiday on the 16th; the leave after it does not count
        $this->assertSame(10 * 8 * self::HOUR, $toDate[$member->getKey()]['2026-12']);
    }

    public function test_holidays_do_not_reduce_the_capacity_of_freelancers(): void
    {
        // Arrange
        $member = Member::factory()->create(['employment_type' => EmploymentType::Freelance]);
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-25'))->create();

        // Act
        $capacities = $this->service->capacitiesByMonth([$member], ['2026-12']);

        // Assert
        $this->assertSame(184 * self::HOUR, $capacities[$member->getKey()]['2026-12']);
    }

    public function test_capacity_is_zero_outside_the_availability_window(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'employment_type' => EmploymentType::Crew,
            'available_from' => '2026-12-14',
            'available_until' => '2027-01-08',
        ]);

        // Act
        $capacities = $this->service->capacitiesByMonth([$member], ['2026-11', '2026-12', '2027-01', '2027-02']);

        // Assert
        $memberCapacities = $capacities[$member->getKey()];
        $this->assertSame(0, $memberCapacities['2026-11']);
        // 14 weekdays from monday 14 to thursday 31
        $this->assertSame(14 * 8 * self::HOUR, $memberCapacities['2026-12']);
        // Friday 1 and monday 4 to friday 8
        $this->assertSame(6 * 8 * self::HOUR, $memberCapacities['2027-01']);
        $this->assertSame(0, $memberCapacities['2027-02']);
    }

    public function test_capacity_uses_the_weekly_capacity_and_working_days_of_the_member(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'weekly_capacity' => 24 * self::HOUR,
            'working_days' => ['monday', 'wednesday', 'friday'],
        ]);

        // Act
        $capacities = $this->service->capacitiesByMonth([$member], ['2026-12']);

        // Assert
        // December 2026: 4 mondays, 5 wednesdays, 4 fridays, 8 hours each
        $this->assertSame(13 * 8 * self::HOUR, $capacities[$member->getKey()]['2026-12']);
    }
}
