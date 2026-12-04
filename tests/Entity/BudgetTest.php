<?php

namespace App\Tests\Entity;

use App\Budget\AmountSchedule;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

class BudgetTest extends TestCase
{
    private function monthly(string $start, ?string $end = null): Budget
    {
        $first = BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable($start));
        $last = $end === null ? null : BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable($end));

        return new Budget($this->createStub(Account::class), $this->createStub(User::class), Budget::TYPE_EXPENSE, Frequency::Monthly, null,
            new AmountSchedule($first, $last, [$first->key() => '100']));
    }

    /** El de referencia: el en curso; si aún no ha empezado, el primero; si ya terminó, el último. */
    public function testPeriodoDeReferencia(): void
    {
        $today = new \DateTimeImmutable('2026-11-11');

        $this->assertSame('2026-11-01', $this->monthly('2026-01-01')->referencePeriod($today)->key());
        $this->assertSame('2027-02-01', $this->monthly('2027-02-01')->referencePeriod($today)->key());
        $this->assertSame('2026-06-01', $this->monthly('2026-01-01', '2026-06-30')->referencePeriod($today)->key());
        $this->assertSame('2026-11-01', $this->monthly('2026-01-01', '2026-11-30')->referencePeriod($today)->key(), 'su último periodo es el en curso');
    }

    public function testBorradoLogico(): void
    {
        $budget = $this->monthly('2026-01-01');
        $this->assertFalse($budget->isDeleted());
        $this->assertNull($budget->getDeletedAt());

        $budget->softDelete();

        $this->assertTrue($budget->isDeleted());
        $this->assertInstanceOf(\DateTimeImmutable::class, $budget->getDeletedAt());
    }
}
