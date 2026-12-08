<?php

namespace App\Budget;

/**
 * Qué cambia al mover las fechas de un presupuesto, para «Qué va a pasar»: los
 * periodos que pasan a contar y los que dejan de contar, el importe inicial
 * nuevo y los cambios de importe que se descartan (claude/presupuestos.md §4.5).
 *
 * Se deduce comparando el horario de antes con el de después de
 * AmountSchedule::withValidity(); no guarda nada.
 */
final class ValidityChange
{
    /**
     * @param list<array{first: BudgetPeriod, last: ?BudgetPeriod, label: string, amount: string}> $added periodos que pasan a contar, con su importe
     * @param list<array{first: BudgetPeriod, last: ?BudgetPeriod, label: string}> $removed periodos que dejan de contar
     * @param list<AmountChange> $discarded
     */
    private function __construct(
        public readonly BudgetPeriod $first,
        public readonly ?BudgetPeriod $last,
        public readonly bool $startChanged,
        public readonly bool $endChanged,
        public readonly array $added,
        public readonly array $removed,
        /** El importe inicial, si cambia (al empezar después, el que regía en el inicio nuevo). */
        public readonly ?string $initial,
        public readonly array $discarded,
    ) {}

    /** Null si la vigencia no cambia. `new` es `old` tras withValidity(). */
    public static function between(AmountSchedule $old, AmountSchedule $new): ?self
    {
        $startChanged = !$new->first->equals($old->first);
        $endChanged = !self::same($new->last, $old->last);
        if (!$startChanged && !$endChanged) {
            return null;
        }

        $added = array_map(
            fn (array $range) => $range + ['amount' => (string) $new->amountAt($range['first'])],
            self::minus($new->first, $new->last, $old->first, $old->last),
        );

        $oldInitial = $old->steps()[$old->first->key()];
        $newInitial = $new->steps()[$new->first->key()];

        return new self(
            $new->first,
            $new->last,
            $startChanged,
            $endChanged,
            $added,
            self::minus($old->first, $old->last, $new->first, $new->last),
            bccomp($oldInitial, $newInitial, 2) === 0 ? null : $newInitial,
            self::discarded($old, $new),
        );
    }

    /** Alguno de los periodos que pasan a contar ya ha cerrado: se evalúa al momento. */
    public function addsClosed(\DateTimeImmutable $today): bool
    {
        foreach ($this->added as $range) {
            if ($range['first']->isClosed($today)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cambios de importe que quedan fuera de la vigencia nueva. No cuenta el
     * primer rango, ni el que regía en el inicio nuevo al empezar después: su
     * importe sigue, como inicial.
     *
     * @return list<AmountChange>
     */
    private static function discarded(AmountSchedule $old, AmountSchedule $new): array
    {
        $changes = $old->changes();

        // El rango que regía en el inicio nuevo: el último que empieza antes o en él.
        $kept = null;
        foreach ($changes as $change) {
            if (!$change->once && $change->from->compare($new->first) <= 0) {
                $kept = $change;
            }
        }

        return array_values(array_filter($changes, fn (AmountChange $change) => !$change->isFirst && $change !== $kept && (
            $change->from->compare($new->first) < 0
            || ($new->last !== null && $change->from->compare($new->last) > 0)
        )));
    }

    /**
     * Periodos de [a1, a2] que no están en [b1, b2] (null: sin fin), como mucho
     * en dos tramos: el de antes de b y el de después. Cada uno con su etiqueta
     * corta: «ene–may 2026», «dic 2026», «desde ene 2027».
     *
     * @return list<array{first: BudgetPeriod, last: ?BudgetPeriod, label: string}>
     */
    private static function minus(BudgetPeriod $a1, ?BudgetPeriod $a2, BudgetPeriod $b1, ?BudgetPeriod $b2): array
    {
        $parts = [];
        if ($a1->compare($b1) < 0) {
            $end = $b1->previous();
            $parts[] = [$a1, $a2 !== null && $a2->compare($end) < 0 ? $a2 : $end];
        }
        if ($b2 !== null && ($a2 === null || $a2->compare($b2) > 0)) {
            $start = $b2->next();
            $parts[] = [$a1->compare($start) > 0 ? $a1 : $start, $a2];
        }

        return array_map(fn (array $part) => ['first' => $part[0], 'last' => $part[1], 'label' => match (true) {
            $part[1] === null           => 'desde ' . $part[0]->shortLabel(),
            $part[1]->equals($part[0])  => $part[0]->shortLabel(),
            default                     => $part[0]->spanLabel($part[1]),
        }], $parts);
    }

    private static function same(?BudgetPeriod $a, ?BudgetPeriod $b): bool
    {
        return $a === null ? $b === null : ($b !== null && $a->equals($b));
    }
}
