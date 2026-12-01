<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetOutcome;
use App\Budget\BudgetPanel;
use App\Budget\BudgetPeriod;
use App\Budget\BudgetRow;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

/** Orden de las filas en el panel: gastos arriba, ingresos debajo. */
class BudgetPanelTest extends TestCase
{
    private function row(string $type, BudgetOutcome $outcome): BudgetRow
    {
        $period = BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable('2026-11-01'));
        $budget = new Budget($this->createStub(Account::class), $this->createStub(User::class), $type, Frequency::Monthly, null,
            new AmountSchedule($period, null, [$period->key() => '500']));

        return new BudgetRow(budget: $budget, outcome: $outcome, from: $period, to: $period, limit: '500.00');
    }

    public function testGastosArribaYCadaGrupoEnSuOrden(): void
    {
        // Por urgencia, como llegan de BudgetEvaluator: ingresos y gastos mezclados.
        $rows = [
            $income1 = $this->row(Budget::TYPE_INCOME, BudgetOutcome::GoalMissed),
            $expense1 = $this->row(Budget::TYPE_EXPENSE, BudgetOutcome::Over),
            $income2 = $this->row(Budget::TYPE_INCOME, BudgetOutcome::GoalPending),
            $expense2 = $this->row(Budget::TYPE_EXPENSE, BudgetOutcome::OnTrack),
        ];
        $panel = new BudgetPanel('current', false, 'noviembre 2026', $rows, 4, new \DateTimeImmutable('2026-11-11'));

        $this->assertSame([$expense1, $expense2, $income1, $income2], $panel->byType());
        $this->assertSame($rows, $panel->rows, 'rows sigue por urgencia');
    }

    public function testConUnSoloTipo(): void
    {
        $rows = [$this->row(Budget::TYPE_INCOME, BudgetOutcome::GoalPending), $this->row(Budget::TYPE_INCOME, BudgetOutcome::GoalReached)];
        $panel = new BudgetPanel('current', false, 'noviembre 2026', $rows, 2, new \DateTimeImmutable('2026-11-11'));

        $this->assertSame($rows, $panel->byType());
    }
}
