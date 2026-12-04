<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetCalendar;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

/** Años y meses del selector de periodo de la página de presupuestos. */
class BudgetCalendarTest extends TestCase
{
    private function budget(Frequency $frequency, string $start, ?string $end = null): Budget
    {
        $first = BudgetPeriod::containing($frequency, new \DateTimeImmutable($start));
        $last = $end === null ? null : BudgetPeriod::containing($frequency, new \DateTimeImmutable($end));

        return new Budget($this->createStub(Account::class), $this->createStub(User::class), Budget::TYPE_EXPENSE, $frequency, null,
            new AmountSchedule($first, $last, [$first->key() => '100']));
    }

    public function testAnios(): void
    {
        $today = new \DateTimeImmutable('2026-11-11');

        $this->assertSame([2026], BudgetCalendar::years([], $today), 'sin presupuestos, el actual');
        $this->assertSame([2026, 2025, 2024], BudgetCalendar::years([$this->budget(Frequency::Monthly, '2024-03-01', '2025-02-28')], $today), 'del primero a hoy');
        $this->assertSame([2027, 2026], BudgetCalendar::years([$this->budget(Frequency::Monthly, '2027-01-01')], $today), 'uno que empieza el año que viene');
        $this->assertSame([2028, 2027, 2026], BudgetCalendar::years([$this->budget(Frequency::Yearly, '2026-01-01', '2028-12-31')], $today), 'uno que termina más adelante');
    }

    public function testMesesConAlgunoVigente(): void
    {
        $budgets = [
            $this->budget(Frequency::Monthly, '2026-03-01', '2026-04-30'),
            // El semanal que termina el domingo 1 de noviembre toca noviembre.
            $this->budget(Frequency::Weekly, '2026-10-26', '2026-11-01'),
        ];

        $this->assertSame([3, 4, 10, 11], BudgetCalendar::months($budgets, 2026));
        $this->assertSame([], BudgetCalendar::months($budgets, 2025));
        $this->assertSame(range(1, 12), BudgetCalendar::months([$this->budget(Frequency::Monthly, '2025-06-01')], 2026), 'sin fin: todo el año');
    }
}
