<?php

namespace App\Budget;

use App\Enum\Frequency;

/**
 * Un periodo de calendario de un presupuesto: la semana (de lunes a domingo), el
 * mes, el trimestre (ene–mar…), el semestre o el año que contiene una fecha.
 *
 * Son periodos de calendario, no anclados a una fecha como los de las
 * recurrentes: así casan con el selector del dashboard y con «este mes». Todo lo
 * que se fecha en un presupuesto (inicio, fin, tramos) cae en el primer o en el
 * último día de uno de estos periodos.
 *
 * Inmutable. Las fechas van siempre a medianoche.
 */
final class BudgetPeriod
{
    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    /** Pública para las fechas cortas de Twig («08 dic»), con las mismas abreviaturas. */
    public const MONTHS_SHORT = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    private function __construct(
        public readonly Frequency $frequency,
        public readonly \DateTimeImmutable $start,
        public readonly \DateTimeImmutable $end,
    ) {}

    /** El periodo de esa frecuencia que contiene la fecha. */
    public static function containing(Frequency $frequency, \DateTimeInterface $date): self
    {
        $day   = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $year  = (int) $day->format('Y');
        $month = (int) $day->format('n');

        $start = match ($frequency) {
            Frequency::Weekly     => $day->modify('-' . ((int) $day->format('N') - 1) . ' days'),
            Frequency::Monthly    => $day->setDate($year, $month, 1),
            Frequency::Quarterly  => $day->setDate($year, intdiv($month - 1, 3) * 3 + 1, 1),
            Frequency::Semiannual => $day->setDate($year, $month <= 6 ? 1 : 7, 1),
            Frequency::Yearly     => $day->setDate($year, 1, 1),
            Frequency::Daily      => throw new \InvalidArgumentException('Los presupuestos no admiten la frecuencia diaria.'),
        };

        return new self($frequency, $start, self::shift($frequency, $start, 1)->modify('-1 day'));
    }

    /**
     * Periodos de esa frecuencia que tocan el rango [from, to], en orden.
     *
     * @return list<self>
     */
    public static function overlapping(Frequency $frequency, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $to = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);
        $periods = [];
        for ($period = self::containing($frequency, $from); $period->start <= $to; $period = $period->next()) {
            $periods[] = $period;
        }

        return $periods;
    }

    /**
     * Periodos de esa frecuencia que **empiezan** en [from, to]. Así se reparten
     * las semanas entre meses: una semana es del mes en el que cae su lunes.
     *
     * @return list<self>
     */
    public static function startingWithin(Frequency $frequency, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $from = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);

        return array_values(array_filter(
            self::overlapping($frequency, $from, $to),
            fn (self $period) => $period->start >= $from,
        ));
    }

    public function next(): self
    {
        return $this->offset(1);
    }

    public function previous(): self
    {
        return $this->offset(-1);
    }

    /** El periodo n posiciones más adelante (o atrás, si n < 0). */
    public function offset(int $n): self
    {
        return self::containing($this->frequency, self::shift($this->frequency, $this->start, $n));
    }

    /** Clave estable del periodo (su primer día): sirve de índice de los tramos. */
    public function key(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function equals(self $other): bool
    {
        return $this->frequency === $other->frequency && $this->start == $other->start;
    }

    /** <0 si este va antes, 0 si es el mismo, >0 si va después. */
    public function compare(self $other): int
    {
        return $this->start <=> $other->start;
    }

    public function contains(\DateTimeInterface $date): bool
    {
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);

        return $day >= $this->start && $day <= $this->end;
    }

    /** Ya terminó: es anterior a hoy. */
    public function isClosed(\DateTimeInterface $today): bool
    {
        return $this->end < \DateTimeImmutable::createFromInterface($today)->setTime(0, 0);
    }

    /** Aún no ha empezado. */
    public function isFuture(\DateTimeInterface $today): bool
    {
        return $this->start > \DateTimeImmutable::createFromInterface($today)->setTime(0, 0);
    }

    public function days(): int
    {
        return (int) $this->start->diff($this->end)->days + 1;
    }

    /** Días transcurridos contando hoy (el día 11 de un mes de 30 da 11). */
    public function elapsedDays(\DateTimeInterface $today): int
    {
        $day = \DateTimeImmutable::createFromInterface($today)->setTime(0, 0);
        if ($day < $this->start) {
            return 0;
        }
        if ($day > $this->end) {
            return $this->days();
        }

        return (int) $this->start->diff($day)->days + 1;
    }

    /** Días que quedan contando hoy (el día 11 de un mes de 30 da 20). */
    public function daysLeft(\DateTimeInterface $today): int
    {
        $elapsed = $this->elapsedDays($today);

        return $elapsed === 0 ? $this->days() : $this->days() - $elapsed + 1;
    }

    /** Fracción transcurrida, de 0 a 1. */
    public function elapsedFraction(\DateTimeInterface $today): float
    {
        return $this->elapsedDays($today) / $this->days();
    }

    /** % transcurrido, redondeado (el día 11 de 30 da 37): el ritmo de «vas rápido». */
    public function elapsedPercent(\DateTimeInterface $today): int
    {
        return (int) round($this->elapsedFraction($today) * 100);
    }

    /** «semana del 9 nov 2026», «noviembre 2026», «oct–dic 2026», «2026». */
    public function label(): string
    {
        return match ($this->frequency) {
            Frequency::Weekly  => 'semana del ' . $this->dayMonthYear($this->start),
            Frequency::Monthly => self::MONTHS[$this->monthIndex()] . ' ' . $this->start->format('Y'),
            default            => $this->shortLabel(),
        };
    }

    /** Como label() pero con el mes abreviado: «nov 2026», «sem. del 9 nov 2026». */
    public function shortLabel(): string
    {
        $year = $this->start->format('Y');

        return match ($this->frequency) {
            Frequency::Weekly     => 'sem. del ' . $this->dayMonthYear($this->start),
            Frequency::Monthly    => self::monthYear($this->start),
            Frequency::Quarterly  => ['ene–mar', 'abr–jun', 'jul–sep', 'oct–dic'][intdiv($this->monthIndex(), 3)] . ' ' . $year,
            Frequency::Semiannual => ($this->monthIndex() < 6 ? 'ene–jun' : 'jul–dic') . ' ' . $year,
            default               => $year,
        };
    }

    /** label() para ir tras una preposición: «después de la semana del 9 nov 2026», «… de noviembre 2026». */
    public function labelWithArticle(): string
    {
        return ($this->frequency === Frequency::Weekly ? 'la ' : '') . $this->label();
    }

    /** Sin el año, para listas dentro de un mismo año: «sem. del 12 oct», «oct», «jul–sep». */
    public function labelWithoutYear(): string
    {
        return match ($this->frequency) {
            Frequency::Weekly  => 'sem. del ' . $this->dayMonth($this->start),
            Frequency::Yearly  => $this->start->format('Y'),
            default            => explode(' ', $this->shortLabel())[0],
        };
    }

    /**
     * Nombre dentro del año que se mira, con el mes entero: «octubre», «sem. del
     * 19 oct», «oct–dic», «2026».
     */
    public function name(): string
    {
        return $this->frequency === Frequency::Monthly ? self::MONTHS[$this->monthIndex()] : $this->labelWithoutYear();
    }

    /**
     * Rótulo bajo su segmento de la tira, en el detalle: la inicial del mes
     * («E», «F»…), el día en que empieza la semana («7 dic»), «ene–mar»,
     * «jul–dic», «2026».
     */
    public function axisLabel(): string
    {
        return match ($this->frequency) {
            Frequency::Monthly => mb_strtoupper(mb_substr(self::MONTHS[$this->monthIndex()], 0, 1)),
            Frequency::Weekly  => $this->dayMonth($this->start),
            default            => $this->labelWithoutYear(),
        };
    }

    /** «en octubre», «en la sem. del 19 oct», «en oct–dic», «en 2025». */
    public function inLabel(): string
    {
        return 'en ' . ($this->frequency === Frequency::Weekly ? 'la ' : '') . $this->name();
    }

    /** Rango de días de una semana: «9–15 nov», «30 nov – 6 dic». El resto, shortLabel(). */
    public function rangeLabel(): string
    {
        if ($this->frequency !== Frequency::Weekly) {
            return $this->shortLabel();
        }

        return $this->start->format('n') === $this->end->format('n')
            ? $this->start->format('j') . '–' . $this->dayMonth($this->end)
            : $this->dayMonth($this->start) . ' – ' . $this->dayMonth($this->end);
    }

    /**
     * Vigencia de un presupuesto que va de este periodo a `last` (null: sin fin),
     * en corto para la tabla de presupuestos: «desde nov 2026», «solo dic 2026»,
     * «nov–dic 2026», «nov 2026 – feb 2027», «ene–sep 2026» (tres trimestres),
     * «2026–2028». Los rangos van del primer mes al último; las semanas, por
     * días: «desde 5 ene 2026», «2 nov – 27 dic 2026».
     */
    public function spanLabel(?self $last): string
    {
        if ($last === null) {
            return 'desde ' . ($this->frequency === Frequency::Weekly ? $this->dayMonthYear($this->start) : $this->shortLabel());
        }
        if ($last->equals($this)) {
            return 'solo ' . $this->shortLabel();
        }

        $from = $this->start;
        $to = $last->end;
        $year = $to->format('Y');
        if ($from->format('Y') !== $year) {
            return match ($this->frequency) {
                Frequency::Yearly => $from->format('Y') . '–' . $year,
                Frequency::Weekly => $this->dayMonthYear($from) . ' – ' . $this->dayMonthYear($to),
                default           => self::monthYear($from) . ' – ' . self::monthYear($to),
            };
        }

        return match ($this->frequency) {
            Frequency::Weekly => ($from->format('n') === $to->format('n') ? $from->format('j') . '–' : $this->dayMonth($from) . ' – ') . $this->dayMonthYear($to),
            default           => self::MONTHS_SHORT[(int) $from->format('n') - 1] . '–' . self::monthYear($to),
        };
    }

    /**
     * Vigencia de este periodo a `last` (null: sin fin) con flecha, en el
     * resumen del modal de edición: «ene 2026 → sin fin», «nov 2026 → feb
     * 2027», «ene–mar 2026 → oct–dic 2027», «solo dic 2026». Las semanas, por
     * días: del lunes de la primera al domingo de la última («2 nov 2026 → 27
     * dic 2026»).
     */
    public function arrowLabel(?self $last): string
    {
        if ($last !== null && $last->equals($this)) {
            return 'solo ' . $this->shortLabel();
        }
        $weekly = $this->frequency === Frequency::Weekly;
        $to = match (true) {
            $last === null => 'sin fin',
            $weekly        => $this->dayMonthYear($last->end),
            default        => $last->shortLabel(),
        };

        return ($weekly ? $this->dayMonthYear($this->start) : $this->shortLabel()) . ' → ' . $to;
    }

    private function monthIndex(): int
    {
        return (int) $this->start->format('n') - 1;
    }

    private function dayMonth(\DateTimeImmutable $date): string
    {
        return $date->format('j') . ' ' . self::MONTHS_SHORT[(int) $date->format('n') - 1];
    }

    /** «5 ene 2026». */
    private function dayMonthYear(\DateTimeImmutable $date): string
    {
        return $this->dayMonth($date) . ' ' . $date->format('Y');
    }

    /** «ene 2026». */
    private static function monthYear(\DateTimeImmutable $date): string
    {
        return self::MONTHS_SHORT[(int) $date->format('n') - 1] . ' ' . $date->format('Y');
    }

    /** El inicio de periodo n posiciones más allá. Seguro: los inicios son día 1 (o lunes). */
    private static function shift(Frequency $frequency, \DateTimeImmutable $start, int $n): \DateTimeImmutable
    {
        return match ($frequency) {
            Frequency::Weekly     => $start->modify(sprintf('%+d days', 7 * $n)),
            Frequency::Monthly    => $start->modify(sprintf('%+d months', $n)),
            Frequency::Quarterly  => $start->modify(sprintf('%+d months', 3 * $n)),
            Frequency::Semiannual => $start->modify(sprintf('%+d months', 6 * $n)),
            Frequency::Yearly     => $start->modify(sprintf('%+d years', $n)),
            Frequency::Daily      => throw new \InvalidArgumentException('Los presupuestos no admiten la frecuencia diaria.'),
        };
    }
}
