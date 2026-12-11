<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Enums\EmploymentType;
use App\Enums\Weekday;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Service\Resourcing\CapacityService;
use App\Service\Resourcing\WeekService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(CapacityService::class)]
#[UsesClass(WeekService::class)]
class CapacityServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private CapacityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(CapacityService::class);
    }

    public function test_capacity_of_a_full_week_is_the_default_weekly_capacity(): void
    {
        // Arrange
        $member = Member::factory()->create();

        // Act
        $capacity = $this->service->capacityFor($member, Carbon::parse('2026-12-09'));

        // Assert
        $this->assertSame(40 * self::HOUR, $capacity);
    }

    public function test_capacity_uses_the_weekly_capacity_of_the_member(): void
    {
        // Arrange
        $member = Member::factory()->create(['weekly_capacity' => 32 * self::HOUR]);

        // Act
        $capacity = $this->service->capacityFor($member, Carbon::parse('2026-12-07'));

        // Assert
        $this->assertSame(32 * self::HOUR, $capacity);
    }

    public function test_leave_across_a_week_boundary_reduces_both_weeks(): void
    {
        // Arrange
        $member = Member::factory()->create();
        // Thursday to Tuesday: thursday and friday of the first week, monday and tuesday of the second week
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-10'), Carbon::parse('2026-12-15'))
            ->create();

        // Act
        $capacities = $this->service->capacitiesFor([$member], ['2026-12-07', '2026-12-14', '2026-12-21']);

        // Assert
        $memberCapacities = $capacities[$member->getKey()];
        $this->assertSame(24 * self::HOUR, $memberCapacities['2026-12-07']->seconds);
        $this->assertSame(2, $memberCapacities['2026-12-07']->leaveDays);
        $this->assertSame(3, $memberCapacities['2026-12-07']->availableDays);
        $this->assertSame(24 * self::HOUR, $memberCapacities['2026-12-14']->seconds);
        $this->assertSame(2, $memberCapacities['2026-12-14']->leaveDays);
        $this->assertSame(40 * self::HOUR, $memberCapacities['2026-12-21']->seconds);
        $this->assertSame(0, $memberCapacities['2026-12-21']->leaveDays);
    }

    public function test_leave_covering_a_whole_week_sets_the_capacity_to_zero(): void
    {
        // Arrange
        $member = Member::factory()->create();
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-05'), Carbon::parse('2026-12-20'))
            ->create();

        // Act
        $capacity = $this->service->capacityFor($member, Carbon::parse('2026-12-14'));

        // Assert
        $this->assertSame(0, $capacity);
    }

    public function test_organization_holiday_reduces_capacity_of_fte_but_not_of_freelance_or_crew(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $fte = Member::factory()->forOrganization($organization)->create(['employment_type' => EmploymentType::Fte]);
        $freelance = Member::factory()->forOrganization($organization)->create(['employment_type' => EmploymentType::Freelance]);
        $crew = Member::factory()->forOrganization($organization)->create(['employment_type' => EmploymentType::Crew]);
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
        // A holiday of another organization does not count
        OrganizationHoliday::factory()->on(Carbon::parse('2026-12-24'))->create();

        // Act
        $capacities = $this->service->capacitiesFor([$fte, $freelance, $crew], ['2026-12-21']);

        // Assert
        $this->assertSame(32 * self::HOUR, $capacities[$fte->getKey()]['2026-12-21']->seconds);
        $this->assertSame(1, $capacities[$fte->getKey()]['2026-12-21']->holidayDays);
        $this->assertSame(40 * self::HOUR, $capacities[$freelance->getKey()]['2026-12-21']->seconds);
        $this->assertSame(0, $capacities[$freelance->getKey()]['2026-12-21']->holidayDays);
        $this->assertSame(40 * self::HOUR, $capacities[$crew->getKey()]['2026-12-21']->seconds);
    }

    public function test_holiday_and_leave_on_the_same_day_count_once(): void
    {
        // Arrange
        $member = Member::factory()->create();
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-25'))->create();
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-24'), Carbon::parse('2026-12-25'))
            ->create();

        // Act
        $capacity = $this->service->capacitiesFor([$member], ['2026-12-21'])[$member->getKey()]['2026-12-21'];

        // Assert
        $this->assertSame(24 * self::HOUR, $capacity->seconds);
        $this->assertSame(2, $capacity->leaveDays);
        $this->assertSame(0, $capacity->holidayDays);
    }

    public function test_capacity_is_zero_outside_the_availability_window(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'employment_type' => EmploymentType::Freelance,
            // Wednesday to the tuesday of the next week
            'available_from' => '2026-12-09',
            'available_until' => '2026-12-15',
        ]);

        // Act
        $capacities = $this->service->capacitiesFor([$member], ['2026-11-30', '2026-12-07', '2026-12-14', '2026-12-21'])[$member->getKey()];

        // Assert
        $this->assertSame(0, $capacities['2026-11-30']->seconds);
        $this->assertSame(24 * self::HOUR, $capacities['2026-12-07']->seconds);
        $this->assertSame(16 * self::HOUR, $capacities['2026-12-14']->seconds);
        $this->assertSame(0, $capacities['2026-12-21']->seconds);
        // Days outside the window are not leave
        $this->assertSame(0, $capacities['2026-12-21']->leaveDays);
    }

    public function test_availability_window_can_be_open_on_one_side(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'employment_type' => EmploymentType::Crew,
            'available_from' => null,
            'available_until' => '2026-12-08',
        ]);

        // Act
        $capacities = $this->service->capacitiesFor([$member], ['2026-11-30', '2026-12-07'])[$member->getKey()];

        // Assert
        $this->assertSame(40 * self::HOUR, $capacities['2026-11-30']->seconds);
        $this->assertSame(16 * self::HOUR, $capacities['2026-12-07']->seconds);
    }

    public function test_custom_working_days_spread_the_weekly_capacity_over_those_days(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'weekly_capacity' => 30 * self::HOUR,
            'working_days' => [Weekday::Monday->value, Weekday::Wednesday->value, Weekday::Friday->value],
        ]);
        // Leave on wednesday
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-16'), Carbon::parse('2026-12-16'))
            ->create();

        // Act
        $capacities = $this->service->capacitiesFor([$member], ['2026-12-07', '2026-12-14'])[$member->getKey()];

        // Assert
        $this->assertSame(30 * self::HOUR, $capacities['2026-12-07']->seconds);
        $this->assertSame(3, $capacities['2026-12-07']->workingDays);
        $this->assertSame(20 * self::HOUR, $capacities['2026-12-14']->seconds);
    }

    public function test_working_days_can_include_the_weekend(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'weekly_capacity' => 20 * self::HOUR,
            'working_days' => [Weekday::Saturday->value, Weekday::Sunday->value],
        ]);
        // Leave on sunday
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-13'), Carbon::parse('2026-12-13'))
            ->create();

        // Act
        $capacity = $this->service->capacityFor($member, Carbon::parse('2026-12-07'));

        // Assert
        $this->assertSame(10 * self::HOUR, $capacity);
    }

    public function test_leave_on_a_non_working_day_changes_nothing(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'weekly_capacity' => 32 * self::HOUR,
            'working_days' => [Weekday::Monday->value, Weekday::Tuesday->value, Weekday::Wednesday->value, Weekday::Thursday->value],
        ]);
        // Friday to sunday
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-11'), Carbon::parse('2026-12-13'))
            ->create();
        // A holiday on a friday does not matter either
        OrganizationHoliday::factory()->forOrganization($member->organization)->on(Carbon::parse('2026-12-18'))->create();

        // Act
        $capacities = $this->service->capacitiesFor([$member], ['2026-12-07', '2026-12-14'])[$member->getKey()];

        // Assert
        $this->assertSame(32 * self::HOUR, $capacities['2026-12-07']->seconds);
        $this->assertSame(0, $capacities['2026-12-07']->leaveDays);
        $this->assertSame(32 * self::HOUR, $capacities['2026-12-14']->seconds);
        $this->assertSame(0, $capacities['2026-12-14']->holidayDays);
    }

    public function test_capacity_rounds_down_to_whole_seconds(): void
    {
        // Arrange
        $member = Member::factory()->create([
            'weekly_capacity' => 10 * self::HOUR,
            'working_days' => [Weekday::Monday->value, Weekday::Tuesday->value, Weekday::Wednesday->value],
        ]);
        MemberLeave::factory()->forMember($member)
            ->between(Carbon::parse('2026-12-07'), Carbon::parse('2026-12-07'))
            ->create();

        // Act
        $capacity = $this->service->capacityFor($member, Carbon::parse('2026-12-07'));

        // Assert
        $this->assertSame(intdiv(10 * self::HOUR * 2, 3), $capacity);
    }

    public function test_weeks_given_as_any_day_are_keyed_by_their_monday(): void
    {
        // Arrange
        $member = Member::factory()->create();

        // Act
        $capacities = $this->service->capacitiesFor([$member], [Carbon::parse('2026-12-10'), '2026-12-16']);

        // Assert
        $this->assertSame(['2026-12-07', '2026-12-14'], array_keys($capacities[$member->getKey()]));
    }

    public function test_batch_returns_nothing_without_members_or_weeks(): void
    {
        // Arrange
        $member = Member::factory()->create();

        // Act & Assert
        $this->assertSame([], $this->service->capacitiesFor([], ['2026-12-07']));
        $this->assertSame([], $this->service->capacitiesFor([$member], []));
    }

    public function test_batch_needs_the_same_number_of_queries_for_many_members(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $oneMember = Member::factory()->forOrganization($organization)->createMany(1);
        $manyMembers = Member::factory()->forOrganization($organization)->createMany(12);
        foreach ($manyMembers as $member) {
            MemberLeave::factory()->forMember($member)
                ->between(Carbon::parse('2026-12-08'), Carbon::parse('2026-12-09'))
                ->create();
        }
        OrganizationHoliday::factory()->forOrganization($organization)->on(Carbon::parse('2026-12-25'))->create();
        $weeks = ['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'];

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->service->capacitiesFor($oneMember, $weeks);
        $queriesForOne = count(DB::getQueryLog());
        DB::flushQueryLog();
        $capacities = $this->service->capacitiesFor($manyMembers, $weeks);
        $queriesForMany = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertSame(2, $queriesForOne);
        $this->assertSame(2, $queriesForMany);
        $this->assertCount(12, $capacities);
        $this->assertSame(24 * self::HOUR, $capacities[$manyMembers[0]->getKey()]['2026-12-07']->seconds);
        $this->assertSame(32 * self::HOUR, $capacities[$manyMembers[0]->getKey()]['2026-12-21']->seconds);
    }

    public function test_batch_skips_the_holiday_query_without_fte_members(): void
    {
        // Arrange
        $member = Member::factory()->create(['employment_type' => EmploymentType::Freelance]);

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->service->capacitiesFor([$member], ['2026-12-07']);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertSame(1, $queries);
    }
}
