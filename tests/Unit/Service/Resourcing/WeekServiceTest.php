<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Resourcing;

use App\Service\Resourcing\WeekService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversClass(WeekService::class)]
class WeekServiceTest extends TestCase
{
    private WeekService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new WeekService;
    }

    public function test_monday_of_returns_the_monday_of_the_iso_week(): void
    {
        // Act
        $fromSunday = $this->service->mondayOf(Carbon::parse('2026-12-13 23:59:00'));
        $fromMonday = $this->service->mondayOf(Carbon::parse('2026-12-07 08:00:00'));
        $fromImmutable = $this->service->mondayOf(CarbonImmutable::parse('2026-12-10'));

        // Assert
        $this->assertSame('2026-12-07 00:00:00', $fromSunday->toDateTimeString());
        $this->assertSame('2026-12-07 00:00:00', $fromMonday->toDateTimeString());
        $this->assertSame('2026-12-07', $fromImmutable->toDateString());
    }

    public function test_monday_of_does_not_change_the_given_date(): void
    {
        // Arrange
        $date = Carbon::parse('2026-12-10 12:00:00');

        // Act
        $this->service->mondayOf($date);

        // Assert
        $this->assertSame('2026-12-10 12:00:00', $date->toDateTimeString());
    }

    public function test_week_key_is_the_date_of_the_monday(): void
    {
        // Act
        $key = $this->service->weekKey(Carbon::parse('2027-01-01'));

        // Assert
        $this->assertSame('2026-12-28', $key);
    }

    public function test_weeks_between_includes_every_week_that_touches_the_range(): void
    {
        // Act
        $weeks = $this->service->weekKeysBetween(Carbon::parse('2026-12-09'), Carbon::parse('2026-12-21'));

        // Assert
        $this->assertSame(['2026-12-07', '2026-12-14', '2026-12-21'], $weeks);
    }

    public function test_weeks_between_with_a_single_day_returns_one_week(): void
    {
        // Act
        $weeks = $this->service->weeksBetween(Carbon::parse('2026-12-13'), Carbon::parse('2026-12-13'));

        // Assert
        $this->assertCount(1, $weeks);
        $this->assertSame('2026-12-07', $weeks[0]->toDateString());
    }

    public function test_weeks_between_fails_if_the_start_is_after_the_end(): void
    {
        // Assert
        $this->expectException(InvalidArgumentException::class);

        // Act
        $this->service->weeksBetween(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-07'));
    }

    public function test_weeks_in_month_are_the_weeks_whose_monday_is_in_the_month(): void
    {
        // Act
        $december = array_map(fn (Carbon $week): string => $week->toDateString(), $this->service->weeksInMonth(2026, 12));
        $february = array_map(fn (Carbon $week): string => $week->toDateString(), $this->service->weeksInMonth(2027, 2));

        // Assert
        $this->assertSame(['2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'], $december);
        $this->assertSame(['2027-02-01', '2027-02-08', '2027-02-15', '2027-02-22'], $february);
    }

    /**
     * @return array<string, array{int, int, list<int>}>
     */
    public static function evenSplitProvider(): array
    {
        return [
            'divides evenly' => [36000, 3, [12000, 12000, 12000]],
            'remainder goes to the last week' => [36000, 7, [5100, 5100, 5100, 5100, 5100, 5100, 5400]],
            'seconds that are not whole minutes stay on the last week' => [3601, 2, [1800, 1801]],
            'one week' => [5000, 1, [5000]],
            'zero' => [0, 4, [0, 0, 0, 0]],
            'less than a minute per week' => [120, 4, [0, 0, 0, 120]],
        ];
    }

    /**
     * @param  list<int>  $expected
     */
    #[DataProvider('evenSplitProvider')]
    public function test_even_split_keeps_the_exact_total_in_whole_minutes(int $seconds, int $weeks, array $expected): void
    {
        // Act
        $split = $this->service->evenSplit($seconds, $weeks);

        // Assert
        $this->assertSame($expected, $split);
        $this->assertSame($seconds, array_sum($split));
        foreach (array_slice($split, 0, -1) as $weekSeconds) {
            $this->assertSame(0, $weekSeconds % 60);
        }
    }

    public function test_even_split_over_weeks_is_keyed_by_week(): void
    {
        // Act
        $split = $this->service->evenSplitOverWeeks(7200, ['2026-12-07', '2026-12-14']);

        // Assert
        $this->assertSame(['2026-12-07' => 3600, '2026-12-14' => 3600], $split);
    }

    public function test_even_split_fails_without_weeks(): void
    {
        // Assert
        $this->expectException(InvalidArgumentException::class);

        // Act
        $this->service->evenSplit(3600, 0);
    }
}
