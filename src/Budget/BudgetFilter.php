<?php

namespace App\Budget;

use App\Entity\Budget;
use App\Entity\Category;
use App\Enum\Frequency;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Filtros de la tabla de la página «Presupuestos»: tipo, frecuencia, categoría y
 * situación. El periodo no es un filtro: lo decide BudgetEvaluator::panel().
 *
 * Se leen de la query ya saneados: lo que no existe en la cuenta (una categoría
 * ajena, una frecuencia inventada) se descarta en vez de filtrar por ello.
 */
final class BudgetFilter
{
    public const PARAMS = ['type', 'frequency', 'category', 'status'];

    /** category=account: los de toda la cuenta. */
    public const ACCOUNT_WIDE = 'account';

    /** Situación hoy: vigentes, por empezar o finalizados. */
    public const STATUS_ACTIVE = 'active';
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_FINISHED = 'finished';

    public function __construct(
        /** Budget::TYPE_* */
        public readonly ?string $type = null,
        public readonly ?Frequency $frequency = null,
        /** id de categoría, ACCOUNT_WIDE o null (todas) */
        public readonly int|string|null $category = null,
        /** STATUS_* */
        public readonly ?string $status = null,
    ) {}

    /**
     * @param list<Budget> $budgets los de la cuenta: solo valen sus categorías
     */
    public static function fromQuery(InputBag $query, array $budgets): self
    {
        $type = $query->getString('type');
        $status = $query->getString('status');
        $category = $query->getString('category');

        if ($category !== self::ACCOUNT_WIDE) {
            $ids = array_map(fn (Category $c) => $c->getId(), self::categoriesOf($budgets));
            $category = \in_array((int) $category, $ids, true) ? (int) $category : null;
        }

        return new self(
            \in_array($type, [Budget::TYPE_EXPENSE, Budget::TYPE_INCOME], true) ? $type : null,
            Frequency::tryFrom($query->getString('frequency')),
            $category,
            \in_array($status, [self::STATUS_ACTIVE, self::STATUS_UPCOMING, self::STATUS_FINISHED], true) ? $status : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->type === null && $this->frequency === null && $this->category === null && $this->status === null;
    }

    public function matches(Budget $budget, \DateTimeInterface $today): bool
    {
        return ($this->type === null || $budget->getType() === $this->type)
            && ($this->frequency === null || $budget->getFrequency() === $this->frequency)
            && match ($this->category) {
                null               => true,
                self::ACCOUNT_WIDE => $budget->isAccountWide(),
                default            => $budget->getCategory()?->getId() === $this->category,
            }
            && match ($this->status) {
                null                  => true,
                self::STATUS_UPCOMING => $budget->isUpcoming($today),
                self::STATUS_FINISHED => $budget->hasEnded($today),
                default               => !$budget->isUpcoming($today) && !$budget->hasEnded($today),
            };
    }

    /**
     * @param list<Budget> $budgets
     * @return list<Budget>
     */
    public function apply(array $budgets, \DateTimeInterface $today): array
    {
        return array_values(array_filter($budgets, fn (Budget $budget) => $this->matches($budget, $today)));
    }

    /**
     * Categorías con presupuesto, por nombre: las del desplegable. Sin las que
     * no tienen ninguno, que solo darían una tabla vacía.
     *
     * @param list<Budget> $budgets
     * @return list<Category>
     */
    public static function categoriesOf(array $budgets): array
    {
        $categories = [];
        foreach ($budgets as $budget) {
            $category = $budget->getCategory();
            if ($category !== null) {
                $categories[$category->getId()] = $category;
            }
        }
        usort($categories, fn (Category $a, Category $b) => strcasecmp($a->getName(), $b->getName()));

        return $categories;
    }

    /**
     * Frecuencias con presupuesto, en su orden natural (semanal → anual).
     *
     * @param list<Budget> $budgets
     * @return list<Frequency>
     */
    public static function frequenciesOf(array $budgets): array
    {
        $used = array_map(fn (Budget $budget) => $budget->getFrequency(), $budgets);

        return array_values(array_filter(Frequency::forBudgets(), fn (Frequency $f) => \in_array($f, $used, true)));
    }
}
