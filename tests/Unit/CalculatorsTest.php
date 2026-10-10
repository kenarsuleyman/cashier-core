<?php

namespace CashierCore\Tests\Unit;

use Carbon\CarbonImmutable;
use CashierCore\Billing\LineItemAllocator;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Billing\ProrationCalculator;
use CashierCore\Enums\Interval;
use CashierCore\Gateway\Data\Money;
use CashierCore\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CalculatorsTest extends TestCase
{
    public function test_money_decimal_conversion(): void
    {
        $this->assertSame('10.5', Money::of(1050, 'TRY')->toDecimalString());
        $this->assertSame('10.50', Money::of(1050, 'TRY')->toDecimalString(trimZeros: false));
        $this->assertSame('10', Money::of(1000, 'TRY')->toDecimalString());
        $this->assertSame('0.05', Money::of(5, 'TRY')->toDecimalString());
        $this->assertSame(1050, Money::fromDecimal('10.5', 'TRY')->amount);
        $this->assertSame(1050, Money::fromDecimal(10.5, 'TRY')->amount);
        $this->assertSame(1005, Money::fromDecimal('10.049', 'TRY')->amount);
        $this->assertSame(1000, Money::fromDecimal('10', 'TRY')->amount);
        $this->assertSame(500, Money::fromDecimal('500', 'JPY')->amount);
    }

    public function test_monthly_boundaries_from_a_month_end_anchor_do_not_drift(): void
    {
        // Anchor: 31 January 2026, 10:00 Istanbul.
        $anchor = CarbonImmutable::parse('2026-01-31 10:00', 'Europe/Istanbul');

        $dates = array_map(
            fn (int $k) => PeriodCalculator::boundary($anchor, Interval::Month, 1, $k)->setTimezone('Europe/Istanbul')->toDateString(),
            [1, 2, 3, 4, 13],
        );

        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2027-02-28'], $dates);
    }

    public function test_leap_day_yearly_anchor(): void
    {
        $anchor = CarbonImmutable::parse('2028-02-29 12:00', 'Europe/Istanbul');

        $this->assertSame('2029-02-28', PeriodCalculator::boundary($anchor, Interval::Year, 1, 1)->setTimezone('Europe/Istanbul')->toDateString());
        $this->assertSame('2032-02-29', PeriodCalculator::boundary($anchor, Interval::Year, 1, 4)->setTimezone('Europe/Istanbul')->toDateString());
    }

    public function test_next_boundary(): void
    {
        $anchor = CarbonImmutable::parse('2026-01-31 10:00', 'Europe/Istanbul');

        // 06:59:59 UTC is one second before the 31 March 10:00 (Istanbul, UTC+3) boundary.
        $next = PeriodCalculator::nextBoundary($anchor, Interval::Month, 1, CarbonImmutable::parse('2026-03-31 06:59:59', 'UTC'));
        $this->assertSame('2026-03-31 10:00', $next->setTimezone('Europe/Istanbul')->format('Y-m-d H:i'));

        // The boundary itself is not "after" it.
        $next = PeriodCalculator::nextBoundary($anchor, Interval::Month, 1, CarbonImmutable::parse('2026-03-31 07:00:00', 'UTC'));
        $this->assertSame('2026-04-30 10:00', $next->setTimezone('Europe/Istanbul')->format('Y-m-d H:i'));

        $weekly = PeriodCalculator::nextBoundary($anchor, Interval::Week, 2, $anchor->addDays(20));
        $this->assertSame('2026-02-28', $weekly->setTimezone('Europe/Istanbul')->toDateString());
    }

    public static function prorations(): array
    {
        // amount, start, end, at, expected
        return [
            'half of 30 days' => [30000, '2026-01-01', '2026-01-31', '2026-01-16', 15000],
            'credit, negative' => [-30000, '2026-01-01', '2026-01-31', '2026-01-16', -15000],
            'one third, rounded' => [10000, '2026-01-01', '2026-01-31', '2026-01-21', 3333],
            'two thirds, rounded half up' => [100, '2026-01-01', '2026-01-04', '2026-01-02', 67],
            'at the start' => [10000, '2026-01-01', '2026-01-31', '2026-01-01', 10000],
            'after the end' => [10000, '2026-01-01', '2026-01-31', '2026-02-05', 0],
        ];
    }

    #[DataProvider('prorations')]
    public function test_proration(int $amount, string $start, string $end, string $at, int $expected): void
    {
        $this->assertSame($expected, ProrationCalculator::prorate(
            $amount, CarbonImmutable::parse($start), CarbonImmutable::parse($end), CarbonImmutable::parse($at),
        ));
    }

    public function test_allocation_always_adds_up(): void
    {
        $this->assertSame([1 => 3334, 2 => 3333, 3 => 3333], LineItemAllocator::distribute([1 => 100, 2 => 100, 3 => 100], 10000));
        $this->assertSame([1 => 7500, 2 => 2500], LineItemAllocator::distribute([1 => 30000, 2 => 10000], 10000));

        mt_srand(42);

        for ($i = 0; $i < 500; $i++) {
            $amounts = array_map(fn () => mt_rand(1, 100000), range(1, mt_rand(1, 6)));
            $target = mt_rand(1, array_sum($amounts));

            $result = LineItemAllocator::distribute($amounts, $target);

            $this->assertSame($target, array_sum($result));

            foreach ($result as $key => $value) {
                $this->assertGreaterThanOrEqual(0, $value);
                $this->assertLessThanOrEqual($amounts[$key], $value);
            }
        }
    }
}
