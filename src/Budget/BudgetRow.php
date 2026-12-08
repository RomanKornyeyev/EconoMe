<?php

namespace App\Budget;

use App\Entity\Budget;

/**
 * Una fila del panel de presupuestos del dashboard: cómo va un presupuesto en lo
 * que se está mirando. Datos, no presentación: los textos los compone
 * BudgetLabels.
 *
 * Tres formas:
 *  - **un periodo** (`summary` false, sin `segments`): límite, llevado, %
 *    transcurrido… En el panel, barra de dinero;
 *  - **resumen** de varios periodos (las semanas de un mes cerrado, o la vista
 *    de año): cuántos cerrados se cumplieron y cuáles no, y el estado de cada
 *    periodo (`segments`) para la tira del panel;
 *  - **un periodo con su tira** (`summary` false, con `segments`): la fila
 *    habla de un periodo (el semanal del mes en curso, esta semana; o el en
 *    curso si aún no hay nada cerrado) y enseña la tira de la vista.
 *
 * La tira cubre toda la vista: los periodos fuera de la vigencia van como hueco
 * (SEGMENT_NONE) y no cuentan en nada.
 *
 * `met` y `closed` se rellenan también en un periodo cerrado (1/1 o 0/1), para
 * que los totales de la vista de año salgan de sumar filas sin distinguir. En
 * un periodo con su tira son los de ese periodo, no los de la tira.
 */
final class BudgetRow
{
    /** Estados de un periodo en la tira. */
    public const SEGMENT_MET = 'met';
    public const SEGMENT_FAILED = 'failed';
    public const SEGMENT_OPEN = 'open';
    public const SEGMENT_FUTURE = 'future';
    /** Fuera de la vigencia del presupuesto: antes de su inicio o tras su fin. */
    public const SEGMENT_NONE = 'none';

    /**
     * @param list<BudgetPeriod> $failed periodos cerrados que no se cumplieron (resumen)
     * @param list<array{period: BudgetPeriod, state: string, spent: string, limit: string, outcome: ?BudgetOutcome, fill: ?int, mark: ?float}> $segments
     *        cada periodo de la vista, en orden, con su estado (SEGMENT_*); en
     *        los huecos, spent y limit van a 0. El en curso lleva además su
     *        situación de ahora (outcome), su relleno (fill, % hasta 100) y
     *        dónde va la línea del límite (mark, como limitMark()); el resto,
     *        null
     */
    public function __construct(
        public readonly Budget $budget,
        public readonly BudgetOutcome $outcome,
        /** Primer y último periodo mirados dentro de la vigencia (el mismo si es uno). */
        public readonly BudgetPeriod $from,
        public readonly BudgetPeriod $to,
        public readonly bool $summary = false,
        public readonly ?string $limit = null,
        public readonly string $spent = '0.00',
        /** Parte de lo llevado que viene de recurrentes. */
        public readonly string $recurring = '0.00',
        /** % transcurrido del periodo; null si no está abierto. */
        public readonly ?int $elapsed = null,
        /** Días que quedan, hoy incluido. */
        public readonly int $daysLeft = 0,
        /** Importe habitual si este periodo tiene un importe puntual. */
        public readonly ?string $usualAmount = null,
        public readonly int $met = 0,
        public readonly int $closed = 0,
        public readonly array $failed = [],
        public readonly array $segments = [],
    ) {}

    /** Llevado sobre el límite (un periodo) o cumplidos sobre cerrados (resumen), en %. */
    public function percent(): int
    {
        if ($this->summary) {
            return $this->closed > 0 ? (int) round($this->met / $this->closed * 100) : 0;
        }

        return self::percentOf($this->spent, $this->limit);
    }

    /** Llevado sobre el límite, en %: la barra y el segmento en curso de la tira. */
    public static function percentOf(string $spent, ?string $limit): int
    {
        if ($limit === null || bccomp($limit, '0', 2) <= 0) {
            return 0;
        }

        return (int) round((float) $spent / (float) $limit * 100);
    }

    /** Ancho de la barra: el % sin pasar de 100. */
    public function barPercent(): int
    {
        return min(100, $this->percent());
    }

    /**
     * Dónde cae la línea del límite (o la meta) en la barra, en %. Sin superarlo,
     * al final (100). Superado, la barra pasa a ser lo llevado y el límite queda
     * dentro (110 % → 90,9). Null en un resumen: no hay límite que marcar.
     */
    public function limitMark(): ?float
    {
        return $this->summary ? null : self::markOf($this->spent, $this->limit);
    }

    /** limitMark() para un llevado y un límite: la barra y el segmento en curso de la tira. */
    public static function markOf(string $spent, ?string $limit): ?float
    {
        if ($limit === null || bccomp($limit, '0', 2) <= 0) {
            return null;
        }
        if (bccomp($spent, $limit, 2) <= 0) {
            return 100.0;
        }

        return round((float) $limit / (float) $spent * 100, 1);
    }

    /** Límite menos llevado (negativo si se ha pasado). */
    public function remaining(): string
    {
        return bcsub($this->limit ?? '0', $this->spent, 2);
    }

    /** Lo que se puede gastar al día lo que queda de periodo. Null si no queda nada. */
    public function perDay(): ?string
    {
        if ($this->daysLeft <= 0 || bccomp($this->remaining(), '0', 2) <= 0) {
            return null;
        }

        return bcdiv($this->remaining(), (string) $this->daysLeft, 2);
    }

    public function isOpen(): bool
    {
        return $this->elapsed !== null;
    }

    /** ¿Se pinta con tira (resumen, o un periodo con su tira) en vez de barra? */
    public function hasStrip(): bool
    {
        return $this->segments !== [];
    }

    /** Un solo periodo: el que se mira. */
    public function period(): BudgetPeriod
    {
        return $this->from;
    }
}
