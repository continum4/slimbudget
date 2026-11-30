<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Budget;
use App\Services\Month;
use PHPUnit\Framework\TestCase;

final class BudgetTest extends TestCase
{
    public function testStatus(): void
    {
        $this->assertSame('unused', Budget::status(0, 0)['key']);
        $this->assertSame('no_budget', Budget::status(0, 10)['key']);
        $this->assertSame('no_records', Budget::status(10, 0)['key']);
        $this->assertSame(['good', '50'], [Budget::status(10, 5)['level'], Budget::status(10, 5)['percent']]);
        $this->assertSame(['good', '100'], [Budget::status(10, 10)['level'], Budget::status(10, 10)['percent']]);
        $this->assertSame(['critical', '100.2'], [Budget::status(1000, 1002)['level'], Budget::status(1000, 1002)['percent']]);
    }

    public function testInstallmentsAddUpToTheTotal(): void
    {
        $this->assertSame(33.33, Budget::installment(100, 3, false));
        $this->assertSame(33.34, Budget::installment(100, 3, true));
        $this->assertSame(100.0, Budget::installment(100, 1, true));
        $this->assertSame(1000.0, Budget::installment(12000, 12, true));
        // 7 payments of 142.86 would be 1000.02: the last one gives the cents back
        $this->assertSame(142.84, Budget::installment(1000, 7, true));
        $this->assertSame(100.0, Budget::planBalance(100, 3, 3));
        $this->assertSame(66.67, Budget::planBalance(100, 3, 2));
        $this->assertSame(33.34, Budget::planBalance(100, 3, 1));
        $this->assertSame(0.0, Budget::planBalance(100, 3, 0));
    }

    public function testDebtPlan(): void
    {
        // Nothing paid yet: the total split over the three months
        $this->assertSame(['2026-11' => 1000.0, '2026-12' => 1000.0, '2027-01' => 1000.0], Budget::debtPlan(3000, '2026-11', '2027-01', [], '2026-11'));
        // Paid less than suggested last month: that month counts what was paid, the rest moves to the months left
        $this->assertSame(['2026-11' => 500.0, '2026-12' => 1250.0, '2027-01' => 1250.0], Budget::debtPlan(3000, '2026-11', '2027-01', ['2026-11' => 500], '2026-12'));
        // Paid more this month: later months ask for less
        $this->assertSame(['2026-11' => 1000.0, '2026-12' => 500.0, '2027-01' => 500.0], Budget::debtPlan(3000, '2026-11', '2027-01', ['2026-11' => 2000], '2026-11'));
        // Paid off
        $this->assertSame(['2026-11' => 3000.0, '2026-12' => 0.0, '2027-01' => 0.0], Budget::debtPlan(3000, '2026-11', '2027-01', ['2026-11' => 3000], '2026-12'));
        // Past due: everything still owed is asked once, in the current month
        $this->assertSame(['2026-11' => 0.0, '2026-12' => 0.0, '2027-01' => 0.0, '2027-02' => 3000.0], Budget::debtPlan(3000, '2026-11', '2027-01', [], '2027-02'));
        // Due the same month it was bought
        $this->assertSame(['2026-11' => 800.0], Budget::debtPlan(800, '2026-11', '2026-11', [], '2026-11'));
        // A deposit before the purchase month lowers what is left to split
        $this->assertSame(['2026-10' => 300.0, '2026-11' => 150.0, '2026-12' => 150.0, '2027-01' => 150.0, '2027-02' => 150.0], Budget::debtPlan(900, '2026-11', '2027-02', ['2026-10' => 300], '2026-11'));
        // A payment already recorded for a later month is not asked again before it
        $this->assertSame(['2026-11' => 150.0, '2026-12' => 150.0, '2027-01' => 300.0, '2027-02' => 300.0], Budget::debtPlan(900, '2026-11', '2027-02', ['2027-01' => 300], '2026-11'));
        // Bought on Nov 28 with the default term: set aside from December to February
        $this->assertSame('2026-12', Budget::debtStart('2026-11-28', '2027-02-28'));
        $this->assertSame(['2026-12' => 3000.0, '2027-01' => 3000.0, '2027-02' => 3000.0], Budget::debtPlan(9000, Budget::debtStart('2026-11-28', '2027-02-28'), '2027-02', [], '2026-11'));
        // A payment in the purchase month counts as paid there; the rest is split from the first month on
        $this->assertSame(['2026-11' => 300.0, '2026-12' => 200.0, '2027-01' => 200.0, '2027-02' => 200.0], Budget::debtPlan(900, '2026-12', '2027-02', ['2026-11' => 300], '2026-11'));
        $this->assertSame(['2026-11' => 300.0, '2026-12' => 200.0, '2027-01' => 200.0, '2027-02' => 200.0], Budget::debtPlan(900, '2026-12', '2027-02', ['2026-11' => 300], '2026-12'));
        // A chosen first month wins over the month after the purchase
        $this->assertSame('2027-01', Budget::debtStart('2026-11-28', '2027-03-28', '2027-01'));
        $this->assertSame(['2027-01' => 3000.0, '2027-02' => 3000.0, '2027-03' => 3000.0], Budget::debtPlan(9000, '2027-01', '2027-03', [], '2026-11'));
        // Due the month it was bought: that same month
        $this->assertSame('2026-11', Budget::debtStart('2026-11-02', '2026-11-30'));
        // Never budgets more than the debt, however it was paid
        foreach ([[], ['2026-11' => 500], ['2026-12' => 2999], ['2026-10' => 100, '2027-03' => 200]] as $paid) {
            foreach (['2026-11', '2026-12', '2027-02', '2027-05'] as $current) {
                $this->assertLessThanOrEqual(3000.01, array_sum(Budget::debtPlan(3000, '2026-11', '2027-01', $paid, $current)), json_encode([$paid, $current]));
            }
        }
    }

    public function testMonths(): void
    {
        $this->assertSame(2, Month::diff('2026-11', '2027-01'));
        $this->assertSame(-1, Month::diff('2026-11', '2026-10'));
        $this->assertSame('2027-01', Month::add('2026-11', 2));
        $this->assertSame('2026-02-28', Month::date('2026-02', 31));
        $this->assertTrue(Month::isValid('2026-12'));
        $this->assertFalse(Month::isValid('2026-13'));
    }
}
