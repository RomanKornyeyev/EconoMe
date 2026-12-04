<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetFilter;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\Category;
use App\Entity\User;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

/** Filtros de la tabla de presupuestos. Hoy es el 11 nov 2026. */
class BudgetFilterTest extends TestCase
{
    private const TODAY = '2026-11-11';

    private function category(int $id, string $name): Category
    {
        $category = $this->createStub(Category::class);
        $category->method('getId')->willReturn($id);
        $category->method('getName')->willReturn($name);

        return $category;
    }

    private function budget(string $type, Frequency $frequency, ?Category $category, string $start, ?string $end = null): Budget
    {
        $first = BudgetPeriod::containing($frequency, new \DateTimeImmutable($start));
        $last = $end === null ? null : BudgetPeriod::containing($frequency, new \DateTimeImmutable($end));

        return new Budget($this->createStub(Account::class), $this->createStub(User::class), $type, $frequency, $category,
            new AmountSchedule($first, $last, [$first->key() => '100']));
    }

    /** @return array<string, Budget> */
    private function budgets(): array
    {
        $ocio = $this->category(3, 'Ocio');
        $alimentacion = $this->category(1, 'alimentación');

        return [
            'comida'   => $this->budget(Budget::TYPE_EXPENSE, Frequency::Monthly, $alimentacion, '2026-01-01'),
            'ocio'     => $this->budget(Budget::TYPE_EXPENSE, Frequency::Weekly, $ocio, '2026-01-05', '2026-06-28'),
            'total'    => $this->budget(Budget::TYPE_EXPENSE, Frequency::Monthly, null, '2026-12-01'),
            'ingresos' => $this->budget(Budget::TYPE_INCOME, Frequency::Quarterly, null, '2026-01-01'),
        ];
    }

    /** @param array<string, string> $query */
    private function names(array $query): array
    {
        $budgets = $this->budgets();
        $filter = BudgetFilter::fromQuery(new InputBag($query), array_values($budgets));
        $kept = $filter->apply(array_values($budgets), new \DateTimeImmutable(self::TODAY));

        return array_keys(array_filter($budgets, fn (Budget $b) => \in_array($b, $kept, true)));
    }

    public function testSinFiltrosNoQuitaNada(): void
    {
        $this->assertTrue(BudgetFilter::fromQuery(new InputBag([]), [])->isEmpty());
        $this->assertSame(['comida', 'ocio', 'total', 'ingresos'], $this->names([]));
    }

    public function testTipoFrecuenciaYCategoria(): void
    {
        $this->assertSame(['ingresos'], $this->names(['type' => 'income']));
        $this->assertSame(['comida', 'total'], $this->names(['frequency' => 'monthly']));
        $this->assertSame(['ocio'], $this->names(['category' => '3']));
        $this->assertSame(['total', 'ingresos'], $this->names(['category' => 'account']), 'los de toda la cuenta');
        $this->assertSame(['total'], $this->names(['type' => 'expense', 'category' => 'account']), 'se combinan');
    }

    public function testSituacion(): void
    {
        $this->assertSame(['comida', 'ingresos'], $this->names(['status' => 'active']));
        $this->assertSame(['total'], $this->names(['status' => 'upcoming']));
        $this->assertSame(['ocio'], $this->names(['status' => 'finished']));
    }

    public function testLoQueNoExisteSeDescarta(): void
    {
        $budgets = array_values($this->budgets());
        $filter = BudgetFilter::fromQuery(new InputBag(['type' => 'otro', 'frequency' => 'daily2', 'category' => '99', 'status' => 'x']), $budgets);

        $this->assertTrue($filter->isEmpty(), 'una categoría de otra cuenta, un tipo o una frecuencia inventados');
    }

    public function testOpcionesDeLosDesplegables(): void
    {
        $budgets = array_values($this->budgets());

        $this->assertSame(['alimentación', 'Ocio'], array_map(fn (Category $c) => $c->getName(), BudgetFilter::categoriesOf($budgets)), 'por nombre, sin distinguir mayúsculas');
        $this->assertSame([Frequency::Weekly, Frequency::Monthly, Frequency::Quarterly], BudgetFilter::frequenciesOf($budgets), 'solo las usadas, en su orden');
    }
}
