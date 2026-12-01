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
     * Qué periodo mira cada presupuesto (claude/presupuestos.md §5.1):
     *  - vista de mes: el periodo que contiene el día 1 del mes (el mes, el
     *    trimestre…). Los semanales, la semana en curso si es el mes actual, las
     *    semanas que empiezan en el mes si ya pasó, o la primera si está por venir;
     *  - vista de año: todos sus periodos del año (los semanales, los que empiezan
     *    en él), resumidos en cumplidos sobre cerrados.
     *
     * Solo se evalúan los periodos de su vigencia, pero la tira de un resumen
     * cubre todos los de la vista: los de fuera, como hueco.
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
            $inView = $this->periodsInView($budget, $yearView, $viewFrom, $viewTo, $tense, $today);
            $periods = array_values(array_filter($inView, fn (BudgetPeriod $period) => $schedule->covers($period)));
            if ($periods !== []) {
                $plans[] = [$budget, $schedule, $periods, $inView];
            }
        }

        $entries = $this->entriesFor($account, $plans);

        $rows = [];
        foreach ($plans as [$budget, $schedule, $periods, $inView]) {
            $own = $entries[spl_object_id($budget)];
            $rows[] = \count($periods) === 1
                ? $this->single($budget, $schedule, $periods[0], $own, $today, $tense === 'past')
                : $this->summary($budget, $schedule, $periods, $inView, $own, $today);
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

    /** @return list<BudgetPeriod> */
    private function periodsInView(Budget $budget, bool $yearView, \DateTimeImmutable $from, \DateTimeImmutable $to, string $tense, \DateTimeImmutable $today): array
    {
        $frequency = $budget->getFrequency();
        $weekly = $frequency === Frequency::Weekly;

        if ($yearView) {
            return $weekly
                ? BudgetPeriod::startingWithin($frequency, $from, $to)
                : BudgetPeriod::overlapping($frequency, $from, $to);
        }
        if (!$weekly) {
            return [BudgetPeriod::containing($frequency, $from)];
        }

        return match ($tense) {
            'current' => [BudgetPeriod::containing($frequency, $today)],
            'past'    => BudgetPeriod::startingWithin($frequency, $from, $to),
            default   => \array_slice(BudgetPeriod::startingWithin($frequency, $from, $to), 0, 1),
        };
    }

    private function single(Budget $budget, AmountSchedule $schedule, BudgetPeriod $period, array $entries, \DateTimeImmutable $today, bool $closedView): BudgetRow
    {
        $limit = $schedule->amountAt($period) ?? '0.00';
        [$spent, $recurring] = $this->sum($entries, $period);
        $usual = $schedule->onceChangeAt($period)?->baseAmount;
        $common = [
            'budget' => $budget, 'from' => $period, 'to' => $period,
            'limit' => $limit, 'spent' => $spent, 'recurring' => $recurring, 'usualAmount' => $usual,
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

    /** @param list<BudgetPeriod> $periods */
    /**
     * @param list<BudgetPeriod> $periods los de la vigencia: los que se evalúan
     * @param list<BudgetPeriod> $inView  todos los de la vista, para la tira
     */
    private function summary(Budget $budget, AmountSchedule $schedule, array $periods, array $inView, array $entries, \DateTimeImmutable $today): BudgetRow
    {
        $met = 0;
        $failed = [];
        $closed = array_values(array_filter($periods, fn (BudgetPeriod $p) => $p->isClosed($today)));

        // Nada cerrado aún (empezó este mes o está por venir): se enseña su periodo
        // en curso o, si no, el primero.
        if ($closed === []) {
            $open = array_values(array_filter($periods, fn (BudgetPeriod $p) => !$p->isFuture($today)));

            return $this->single($budget, $schedule, $open[0] ?? $periods[0], $entries, $today, false);
        }

        // Cada periodo de la vista con su estado, para la tira: así cubre siempre
        // el mes o el año entero, y lo que cae fuera de la vigencia va como
        // hueco. Solo los cerrados de la vigencia cuentan en «X de Y»: el en
        // curso y los futuros aún no se pueden juzgar.
        $segments = [];
        foreach ($inView as $period) {
            if (!$schedule->covers($period)) {
                $segments[] = ['period' => $period, 'state' => BudgetRow::SEGMENT_NONE, 'spent' => '0.00', 'limit' => '0.00'];
                continue;
            }
            $limit = $schedule->amountAt($period) ?? '0.00';
            [$spent] = $this->sum($entries, $period);
            if ($period->isFuture($today)) {
                $state = BudgetRow::SEGMENT_FUTURE;
            } elseif (!$period->isClosed($today)) {
                $state = BudgetRow::SEGMENT_OPEN;
            } elseif (self::isSuccess($budget, $spent, $limit)) {
                $state = BudgetRow::SEGMENT_MET;
                $met++;
            } else {
                $state = BudgetRow::SEGMENT_FAILED;
                $failed[] = $period;
            }
            $segments[] = ['period' => $period, 'state' => $state, 'spent' => $spent, 'limit' => $limit];
        }

        $ratio = $met / \count($closed);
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
            closed: \count($closed),
            failed: $failed,
            segments: $segments,
        );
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
