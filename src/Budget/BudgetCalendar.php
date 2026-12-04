<?php

namespace App\Budget;

use App\Entity\Budget;

/**
 * Qué ofrece el selector de periodo de la página «Presupuestos»
 * (partials/_period_selector.html.twig): los años con algún presupuesto y, del
 * año elegido, los meses en los que hay alguno vigente. Los demás meses se
 * pueden elegir igual, pero salen atenuados, como en el dashboard los que no
 * tienen movimientos.
 */
final class BudgetCalendar
{
    /**
     * Del año en que empieza el primero al último en que hay alguno vigente; uno
     * sin fin llega hasta este año. Siempre incluye el año actual.
     *
     * @param list<Budget> $budgets
     * @return list<int> de mayor a menor, como DashboardController
     */
    public static function years(array $budgets, \DateTimeInterface $today): array
    {
        $current = (int) $today->format('Y');
        $first = $current;
        $last = $current;
        foreach ($budgets as $budget) {
            $first = min($first, (int) $budget->getStartDate()->format('Y'));
            $last = max($last, (int) ($budget->getEndDate() ?? $budget->getStartDate())->format('Y'));
        }

        return range($last, $first);
    }

    /**
     * Meses de ese año en los que algún presupuesto está vigente, aunque sea un
     * día: el semanal que termina el domingo 1 sale en ese mes, igual que la
     * vista de mes enseña las semanas que lo tocan.
     *
     * @param list<Budget> $budgets
     * @return list<int> de 1 a 12
     */
    public static function months(array $budgets, int $year): array
    {
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $from = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
            $to = $from->modify('last day of this month');
            foreach ($budgets as $budget) {
                if ($budget->getStartDate() <= $to && ($budget->getEndDate() === null || $budget->getEndDate() >= $from)) {
                    $months[] = $month;
                    break;
                }
            }
        }

        return $months;
    }
}
