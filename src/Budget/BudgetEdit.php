<?php

namespace App\Budget;

use App\Entity\Budget;
use App\Form\BudgetEditType;

/**
 * Lo que se pide en el modal de edición: las fechas (siempre) y, si se ha
 * escrito, un importe nuevo con su alcance. BudgetEditor lo aplica en ese
 * orden: primero las fechas y luego el importe.
 */
final class BudgetEdit
{
    public function __construct(
        public readonly BudgetPeriod $first,
        public readonly ?BudgetPeriod $last,
        /** Null: el importe no cambia. */
        public readonly ?string $amount = null,
        /** Uno de BudgetEditType::SCOPE_*; null sin importe. */
        public readonly ?string $scope = null,
        /** El periodo de «solo» o «desde»; null con «todo el historial» o sin importe. */
        public readonly ?BudgetPeriod $period = null,
    ) {}

    /**
     * Desde los datos ya validados de BudgetEditType: claves 'Y-m-d' de periodos
     * de la frecuencia del presupuesto.
     *
     * @param array<string, mixed> $data
     */
    public static function fromForm(Budget $budget, array $data): self
    {
        $period = fn (?string $key) => $key === null || $key === '' ? null : BudgetPeriod::containing($budget->getFrequency(), new \DateTimeImmutable($key));
        $amount = $data['amount'] ?? null;
        $scope = $amount === null ? null : ($data['scope'] ?? null);

        return new self(
            $period($data['start']),
            $period($data['end'] ?? null),
            $amount,
            $scope,
            $scope === null || $scope === BudgetEditType::SCOPE_ALL ? null : $period($data['period'] ?? null),
        );
    }

    /** Cambian las fechas respecto a las del presupuesto. */
    public function changesDates(Budget $budget): bool
    {
        $last = $budget->lastPeriod();

        return !$this->first->equals($budget->firstPeriod())
            || ($this->last === null ? $last !== null : ($last === null || !$this->last->equals($last)));
    }
}
