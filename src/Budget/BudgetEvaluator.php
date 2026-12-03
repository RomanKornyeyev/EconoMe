<?php

namespace App\Budget;

use App\Entity\Account;
use App\Entity\Budget;
use App\Enum\Frequency;
use App\Repository\TransactionRepository;

/**
 * Evalúa presupuestos: cuánto se lleva en cada periodo y cómo va o cómo quedó.
 *
 * Lo llevado sale de una sola consulta por cuenta y rango
 * (TransactionRepository::dailyTotalsByCategory), repartida aquí en periodos.
 * Solo cuentan los movimientos del mismo tipo que el presupuesto; los de toda la
 * cuenta incluyen también los que no tienen categoría.
 *
 * Devuelve datos (BudgetRow, BudgetPanel), no textos: los compone la plantilla.
 */
class BudgetEvaluator
{
    /** % a partir del cual un límite de gasto está «cerca». */
    public const NEAR_PERCENT = 80;

    /**
     * Puntos por delante del ritmo a partir de los que un límite de gasto «va
     * rápido» (60 % gastado con el 37 % del mes pasado). Con menos margen, una
     * compra grande al principio del periodo ya saltaría.
     */
    public const PACE_MARGIN = 20;

    public function __construct(
        private TransactionRepository $transactions,
    ) {}

    /**
     * El panel del dashboard para el mes (o el año, con month = 0) que se mira.
     *
     * Cada presupuesto mira los periodos que tocan la vista (periodsInView;
     * claude/presupuestos.md §5.1). Si es uno (el mes, el trimestre que lo
     * contiene…), barra de dinero. Si son varios (las semanas del mes, los meses
     * del año…), tira (strip()). Solo se evalúan los de su vigencia; la tira
     * enseña también los de fuera, como hueco.
     *
     * @param list<Budget> $budgets
     */
    public function panel(Account $account, array $budgets, int $year, int $month, \DateTimeImmutable $today): BudgetPanel
    {
        $today = $today->setTime(0, 0);
        $yearView = $month < 1 || $month > 12;
        $viewFrom = $yearView ? new \DateTimeImmutable("$year-01-01") : new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $viewTo = $yearView ? new \DateTimeImmutable("$year-12-31") : $viewFrom->modify('last day of this month');
        $tense = $viewTo < $today ? 'past' : ($viewFrom > $today ? 'future' : 'current');

        // Por presupuesto, los periodos de la vista ($inView, para la tira) y, de
        // ellos, los de su vigencia ($periods, los que se evalúan).
        $plans = [];
        foreach ($budgets as $budget) {
            $schedule = $budget->getSchedule();
            $inView = self::periodsInView($budget->getFrequency(), $yearView, $viewFrom, $viewTo);
            $periods = array_values(array_filter($inView, fn (BudgetPeriod $period) => $schedule->covers($period)));
            if ($periods !== []) {
                $plans[] = [$budget, $schedule, $periods, $inView];
            }
        }

        $entries = $this->entriesFor($account, $plans);

        $rows = [];
        foreach ($plans as [$budget, $schedule, $periods, $inView]) {
            $own = $entries[spl_object_id($budget)];
            $rows[] = \count($inView) === 1
                ? $this->single($budget, $schedule, $periods[0], $own, $today, $tense === 'past')
                : $this->strip($budget, $schedule, $periods, $inView, $own, $today, !$yearView && $tense === 'current', $tense === 'past');
        }

        usort($rows, fn (BudgetRow $a, BudgetRow $b) => [$a->outcome->rank(), $a->budget->getName()] <=> [$b->outcome->rank(), $b->budget->getName()]);

        return new BudgetPanel(
            $tense,
            $yearView,
            $yearView ? (string) $year : BudgetPeriod::containing(Frequency::Monthly, $viewFrom)->label(),
            $rows,
            \count($budgets),
            $today,
        );
    }

    /**
     * Cómo va cada presupuesto en su periodo en curso (la lista de la página).
     * Si aún no ha empezado, su primer periodo; si ya terminó, el último.
     *
     * @param list<Budget> $budgets
     * @return array<int, BudgetRow> id del presupuesto => fila
     */
    public function current(Account $account, array $budgets, \DateTimeImmutable $today): array
    {
        $today = $today->setTime(0, 0);
        $plans = [];
        foreach ($budgets as $budget) {
            $period = $budget->periodAt($today);
            $schedule = $budget->getSchedule();
            if (!$schedule->covers($period)) {
                $period = $budget->isUpcoming($today) ? $schedule->first : $schedule->last;
            }
            $plans[] = [$budget, $schedule, [$period]];
        }

        $entries = $this->entriesFor($account, $plans);

        $rows = [];
        foreach ($plans as [$budget, $schedule, $periods]) {
            $rows[$budget->getId()] = $this->single($budget, $schedule, $periods[0], $entries[spl_object_id($budget)], $today, false);
        }

        return $rows;
    }

    /**
     * Lo llevado en cada periodo cerrado de la vigencia, para el resumen de
     * «todo el historial» (qué periodos cambiarían de resultado).
     *
     * @return list<array{period: BudgetPeriod, spent: string}>
     */
    public function closedHistory(Budget $budget, \DateTimeImmutable $today): array
    {
        $today = $today->setTime(0, 0);
        $first = $budget->firstPeriod();
        $lastClosed = $budget->periodAt($today)->previous();
        if ($budget->lastPeriod() !== null && $budget->lastPeriod()->compare($lastClosed) < 0) {
            $lastClosed = $budget->lastPeriod();
        }
        if ($lastClosed->compare($first) < 0) {
            return [];
        }

        $periods = BudgetPeriod::overlapping($budget->getFrequency(), $first->start, $lastClosed->end);
        $entries = $this->entriesFor($budget->getAccount(), [[$budget, $budget->getSchedule(), $periods]])[spl_object_id($budget)];

        return array_map(fn (BudgetPeriod $period) => [
            'period' => $period,
            'spent'  => $this->sum($entries, $period)[0],
        ], $periods);
    }

    /** Lo llevado en un periodo y la parte que viene de recurrentes. */
    public function spentIn(Budget $budget, BudgetPeriod $period): array
    {
        $entries = $this->entriesFor($budget->getAccount(), [[$budget, $budget->getSchedule(), [$period]]])[spl_object_id($budget)];

        return $this->sum($entries, $period);
    }

    /**
     * Cómo va un periodo abierto. Gasto: pasado, cerca (80 %), rápido o bien.
     * Meta: alcanzada o en camino.
     *
     * «Rápido» es ir PACE_MARGIN puntos por delante del ritmo sin llegar aún al
     * 80 %. Se mide sin las recurrentes: un cargo fijo el día 1 (la hipoteca) no
     * es ir rápido, así que el ritmo se compara con lo que dejan libre.
     *
     * @param int $elapsed % transcurrido del periodo
     */
    public static function liveOutcome(Budget $budget, string $spent, string $recurring, string $limit, int $elapsed): BudgetOutcome
    {
        if (!$budget->isExpense()) {
            return bccomp($spent, $limit, 2) >= 0 ? BudgetOutcome::GoalReached : BudgetOutcome::GoalPending;
        }
        if (bccomp($spent, $limit, 2) > 0) {
            return BudgetOutcome::Over;
        }
        if (self::reaches($spent, $limit, self::NEAR_PERCENT)) {
            return BudgetOutcome::Near;
        }
        if (self::reaches(bcsub($spent, $recurring, 2), bcsub($limit, $recurring, 2), $elapsed + self::PACE_MARGIN)) {
            return BudgetOutcome::Fast;
        }

        return BudgetOutcome::OnTrack;
    }

    /** ¿part es al menos el percent % de whole? Exacto (bcmath): 228 de 400 es el 57 %, no el 56,99…. */
    private static function reaches(string $part, string $whole, int $percent): bool
    {
        return bccomp($whole, '0', 2) > 0
            && bccomp(bcmul($part, '100', 2), bcmul($whole, (string) $percent, 2), 2) >= 0;
    }

    /** ¿Se cumple con ese límite? Gasto: no pasarse. Meta: llegar. */
    public static function isSuccess(Budget $budget, string $spent, string $limit): bool
    {
        return $budget->isExpense()
            ? bccomp($spent, $limit, 2) <= 0
            : bccomp($spent, $limit, 2) >= 0;
    }

    // ── Interno ───────────────────────────────────────────────────────────

    /**
     * Periodos que tocan lo que se mira, de la vigencia o no. En la vista de mes,
     * uno (el mes, o el trimestre, semestre o año que lo contiene) salvo los
     * semanales: las semanas que tocan el mes, así que la de un cambio de mes
     * sale en los dos. En la de año, los semanales son los que **empiezan** en él:
     * cada semana, en un solo año.
     *
     * @return list<BudgetPeriod>
     */
    private static function periodsInView(Frequency $frequency, bool $yearView, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $yearView && $frequency === Frequency::Weekly
            ? BudgetPeriod::startingWithin($frequency, $from, $to)
            : BudgetPeriod::overlapping($frequency, $from, $to);
    }

    /**
     * Fila de un periodo: su barra de dinero o, con $segments, la tira de la
     * vista (strip()).
     *
     * @param list<array<string, mixed>> $segments
     */
    private function single(Budget $budget, AmountSchedule $schedule, BudgetPeriod $period, array $entries, \DateTimeImmutable $today, bool $closedView, array $segments = []): BudgetRow
    {
        $limit = $schedule->amountAt($period) ?? '0.00';
        [$spent, $recurring] = $this->sum($entries, $period);
        $usual = $schedule->onceChangeAt($period)?->baseAmount;
        $common = [
            'budget' => $budget, 'from' => $period, 'to' => $period,
            'limit' => $limit, 'spent' => $spent, 'recurring' => $recurring, 'usualAmount' => $usual,
            'segments' => $segments,
        ];

        if ($period->isFuture($today)) {
            return new BudgetRow(...$common, outcome: BudgetOutcome::Pending);
        }

        if ($period->isClosed($today)) {
            $success = self::isSuccess($budget, $spent, $limit);
            $outcome = $budget->isExpense()
                ? ($success ? BudgetOutcome::Met : BudgetOutcome::Exceeded)
                : ($success ? BudgetOutcome::GoalReached : BudgetOutcome::GoalMissed);

            return new BudgetRow(...$common, outcome: $outcome, met: $success ? 1 : 0, closed: 1, failed: $success ? [] : [$period]);
        }

        $elapsed = $period->elapsedPercent($today);
        $outcome = self::liveOutcome($budget, $spent, $recurring, $limit, $elapsed);

        // Un trimestre aún abierto visto desde un mes cerrado: se avisa si ya se
        // ha pasado, pero si no, solo «en curso»; aún no se puede juzgar.
        if ($closedView && \in_array($outcome, [BudgetOutcome::OnTrack, BudgetOutcome::Fast, BudgetOutcome::Near, BudgetOutcome::GoalPending], true)) {
            $outcome = BudgetOutcome::Running;
        }

        return new BudgetRow(
            ...$common,
            outcome: $outcome,
            elapsed: $elapsed,
            daysLeft: $period->daysLeft($today),
        );
    }

    /**
     * Fila con tira: varios periodos en la vista (las semanas que tocan el mes,
     * los meses del año…). La tira cubre todos los de la vista, así que se lee
     * como una línea de tiempo: los de fuera de la vigencia, como hueco, y el en
     * curso, relleno con lo llevado.
     *
     * Lo que dice la fila (etiqueta, cifra y urgencia):
     *  - por defecto, el resumen de los cerrados de la vigencia: «3 de 4
     *    semanas»;
     *  - en el mes en curso ($live), o si aún no hay nada cerrado que resumir, un
     *    periodo: el primero sin cerrar de la vigencia (el en curso, o el primero
     *    por venir) o, si ya terminó, el último. Así el semanal del mes en curso
     *    sigue hablando de esta semana, y su urgencia es la de esta semana.
     *    Desde un mes cerrado ($closedView), un periodo aún abierto es solo «en
     *    curso», como en single().
     *
     * @param list<BudgetPeriod> $periods los de la vigencia: los que se evalúan
     * @param list<BudgetPeriod> $inView  todos los de la vista, para la tira
     */
    private function strip(Budget $budget, AmountSchedule $schedule, array $periods, array $inView, array $entries, \DateTimeImmutable $today, bool $live, bool $closedView): BudgetRow
    {
        // Solo los cerrados de la vigencia cuentan en «X de Y»: el en curso y los
        // futuros aún no se pueden juzgar, y los huecos no existían.
        $segments = [];
        $met = 0;
        $closed = 0;
        $failed = [];
        foreach ($inView as $period) {
            if (!$schedule->covers($period)) {
                $segments[] = self::segment($period, BudgetRow::SEGMENT_NONE);
                continue;
            }
            $limit = $schedule->amountAt($period) ?? '0.00';
            [$spent, $recurring] = $this->sum($entries, $period);
            if ($period->isFuture($today)) {
                $segments[] = self::segment($period, BudgetRow::SEGMENT_FUTURE, $spent, $limit);
            } elseif (!$period->isClosed($today)) {
                $outcome = self::liveOutcome($budget, $spent, $recurring, $limit, $period->elapsedPercent($today));
                $segments[] = self::segment($period, BudgetRow::SEGMENT_OPEN, $spent, $limit, $outcome);
            } else {
                $closed++;
                if (self::isSuccess($budget, $spent, $limit)) {
                    $met++;
                    $segments[] = self::segment($period, BudgetRow::SEGMENT_MET, $spent, $limit);
                } else {
                    $failed[] = $period;
                    $segments[] = self::segment($period, BudgetRow::SEGMENT_FAILED, $spent, $limit);
                }
            }
        }

        if ($live || $closed === 0) {
            $unclosed = array_values(array_filter($periods, fn (BudgetPeriod $p) => !$p->isClosed($today)));

            return $this->single($budget, $schedule, $unclosed[0] ?? $periods[\count($periods) - 1], $entries, $today, $closedView, $segments);
        }

        $ratio = $met / $closed;
        $outcome = match (true) {
            $ratio >= 1   => BudgetOutcome::AllMet,
            $ratio >= 0.8 => BudgetOutcome::MostlyMet,
            $ratio >= 0.5 => BudgetOutcome::PartlyMet,
            default       => BudgetOutcome::RarelyMet,
        };

        return new BudgetRow(
            budget: $budget,
            outcome: $outcome,
            from: $periods[0],
            to: $periods[\count($periods) - 1],
            summary: true,
            met: $met,
            closed: $closed,
            failed: $failed,
            segments: $segments,
        );
    }

    /**
     * Un segmento de la tira. El en curso se pinta como una barra de dinero en
     * pequeño: lleva su estado de ahora ($outcome), cuánto rellenarlo (fill: lo
     * llevado sobre el límite, hasta 100) y dónde va la línea del límite (mark:
     * al final si no se ha pasado; dentro si se ha pasado, como en la barra).
     *
     * @return array{period: BudgetPeriod, state: string, spent: string, limit: string, outcome: ?BudgetOutcome, fill: ?int, mark: ?float}
     */
    private static function segment(BudgetPeriod $period, string $state, string $spent = '0.00', string $limit = '0.00', ?BudgetOutcome $outcome = null): array
    {
        $live = $outcome !== null;

        return [
            'period'  => $period,
            'state'   => $state,
            'spent'   => $spent,
            'limit'   => $limit,
            'outcome' => $outcome,
            'fill'    => $live ? min(100, BudgetRow::percentOf($spent, $limit)) : null,
            'mark'    => $live ? BudgetRow::markOf($spent, $limit) : null,
        ];
    }

    /**
     * Movimientos de cada plan ya filtrados por su presupuesto (tipo y ámbito), de
     * una sola consulta sobre el rango que cubren todos.
     *
     * @param list<array{0: Budget, 1: AmountSchedule, 2: list<BudgetPeriod>, 3: list<BudgetPeriod>}> $plans
     *        los movimientos se piden para los periodos de la vigencia (2): los huecos no los necesitan
     * @return array<int, list<array{date: string, total: string, recurring: string}>> spl_object_id del presupuesto => movimientos
     */
    private function entriesFor(Account $account, array $plans): array
    {
        if ($plans === []) {
            return [];
        }

        $from = null;
        $to = null;
        foreach ($plans as [, , $periods]) {
            foreach ($periods as $period) {
                $from = $from === null || $period->start < $from ? $period->start : $from;
                $to = $to === null || $period->end > $to ? $period->end : $to;
            }
        }

        $rows = $this->transactions->dailyTotalsByCategory($account, $from, $to);

        $entries = [];
        foreach ($plans as [$budget]) {
            $categoryId = $budget->getCategory()?->getId();
            $entries[spl_object_id($budget)] = array_values(array_filter(
                $rows,
                fn (array $row) => $row['type'] === $budget->getType()
                    && ($budget->isAccountWide() || $row['categoryId'] === $categoryId),
            ));
        }

        return $entries;
    }

    /**
     * @param list<array{date: string, total: string, recurring: string}> $entries
     * @return array{0: string, 1: string} llevado y parte de recurrentes
     */
    private function sum(array $entries, BudgetPeriod $period): array
    {
        $start = $period->start->format('Y-m-d');
        $end = $period->end->format('Y-m-d');
        $spent = '0.00';
        $recurring = '0.00';
        foreach ($entries as $entry) {
            if ($entry['date'] >= $start && $entry['date'] <= $end) {
                $spent = bcadd($spent, $entry['total'], 2);
                $recurring = bcadd($recurring, $entry['recurring'], 2);
            }
        }

        return [$spent, $recurring];
    }
}
