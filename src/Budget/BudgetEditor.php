<?php

namespace App\Budget;

use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\Category;
use App\Entity\User;
use App\Enum\Frequency;
use App\Form\BudgetEditType;
use App\Repository\BudgetRepository;

/**
 * Casos de uso de los presupuestos que no son pura lógica de tramos: crear,
 * comprobar la unicidad y editar (fechas e importe) con su resumen previo.
 *
 * El resumen («Al guardar»; hasta el 08/12/2026, «Qué va a pasar») se calcula
 * aquí, en el servidor, con el mismo AmountSchedule que luego guarda: así la
 * lógica de tramos no se duplica en JS.
 */
class BudgetEditor
{
    public function __construct(
        private BudgetRepository $budgets,
        private BudgetEvaluator $evaluator,
    ) {}

    /** Un presupuesto nuevo, sin persistir. */
    public function create(
        Account $account,
        User $user,
        string $type,
        Frequency $frequency,
        ?Category $category,
        BudgetPeriod $first,
        ?BudgetPeriod $last,
        string $amount,
    ): Budget {
        return new Budget($account, $user, $type, $frequency, $category, AmountSchedule::initial($first, $last, $amount));
    }

    /**
     * Presupuesto con el que chocaría uno con estos datos (mismo tipo, ámbito y
     * frecuencia, vigencias solapadas), o null si no hay ninguno.
     */
    public function findClash(Account $account, string $type, Frequency $frequency, ?Category $category, BudgetPeriod $first, ?BudgetPeriod $last): ?Budget
    {
        return $this->budgets->findOverlapping($account, $type, $frequency, $category, $first, $last)[0] ?? null;
    }

    /**
     * Presupuesto con el que chocaría este con las fechas nuevas, o null. Sin
     * cambio de fechas no hay nada que comprobar.
     */
    public function findEditClash(Budget $budget, BudgetEdit $edit): ?Budget
    {
        if (!$edit->changesDates($budget)) {
            return null;
        }

        return $this->budgets->findOverlapping(
            $budget->getAccount(), $budget->getType(), $budget->getFrequency(), $budget->getCategory(),
            $edit->first, $edit->last, $budget,
        )[0] ?? null;
    }

    /**
     * Los tramos tras la edición: primero las fechas (AmountSchedule::withValidity())
     * y luego, si lo hay, el importe con su alcance.
     */
    public function schedule(Budget $budget, BudgetEdit $edit): AmountSchedule
    {
        $schedule = $budget->getSchedule()->withValidity($edit->first, $edit->last);

        return $edit->amount === null ? $schedule : self::withAmount($schedule, $edit);
    }

    /**
     * Qué va a pasar si se aplica la edición: datos para «Al guardar»
     * (budget/_preview.html.twig).
     *
     *  - validity: qué cambia con las fechas (null si no cambian), y
     *    addsClosed: si entran periodos ya cerrados, que se evalúan al momento.
     *  - change: qué cambia con el importe, sobre las fechas nuevas (null sin
     *    importe). `unchanged` si el importe no cambia ningún tramo; `was`, el
     *    importe al que sustituye (null si es el mismo); `current`, cómo queda
     *    el periodo en curso si le afecta, con el límite nuevo y con el de
     *    ahora; `discarded`, los cambios que se pierden; `replaced`, con «todo
     *    el historial», sus importes si tenía más de uno; `flips`, los periodos
     *    cerrados que cambian de resultado (con cualquier alcance que llegue a
     *    ellos).
     *  - unchanged: la edición entera no cambia nada.
     *
     * @return array{
     *     unchanged: bool,
     *     validity: ?ValidityChange,
     *     addsClosed: bool,
     *     change: ?array{
     *         unchanged: bool,
     *         scope: string,
     *         period: ?BudgetPeriod,
     *         amount: string,
     *         was: ?string,
     *         returnTo: ?string,
     *         current: ?array{
     *             period: BudgetPeriod, spent: string, limit: string, was: ?string,
     *             percent: int, elapsed: int, outcome: BudgetOutcome, before: ?BudgetOutcome,
     *             mark: ?float, wasMark: ?float,
     *         },
     *         discarded: list<AmountChange>,
     *         replaced: list<string>,
     *         flips: list<array{period: BudgetPeriod, success: bool}>,
     *     },
     * }
     */
    public function preview(Budget $budget, BudgetEdit $edit, \DateTimeImmutable $today): array
    {
        $old = $budget->getSchedule();
        $dated = $old->withValidity($edit->first, $edit->last);
        $new = $edit->amount === null ? $dated : self::withAmount($dated, $edit);
        $validity = ValidityChange::between($old, $dated);

        return [
            'unchanged'  => $new->equals($old),
            'validity'   => $validity,
            'addsClosed' => $validity?->addsClosed($today) ?? false,
            'change'     => $edit->amount === null ? null : $this->amountPreview($budget, $old, $dated, $new, $edit, $today),
        ];
    }

    /**
     * La parte del importe de «Al guardar». `base` son los tramos con las
     * fechas ya cambiadas, sobre los que se aplica el importe (`new`); `old`, los
     * guardados, con los que se compara lo de ahora: lo ya cerrado y cómo va el
     * periodo en curso.
     *
     * @return array<string, mixed> ver preview()
     */
    private function amountPreview(Budget $budget, AmountSchedule $old, AmountSchedule $base, AmountSchedule $new, BudgetEdit $edit, \DateTimeImmutable $today): array
    {
        $scope = (string) $edit->scope;
        $period = $edit->period;
        $current = $budget->periodAt($today);
        $amount = bcadd((string) $edit->amount, '0', 2);

        // A qué importe sustituye: el del periodo del cambio («solo» o «desde») o,
        // con «todo el historial», el del de referencia (el en curso; si cae fuera
        // de las fechas nuevas, el primero o el último de ellas).
        $was = $base->amountAt($period ?? self::within($budget->referencePeriod($today), $base));

        // «Solo»: a qué importe se vuelve en el periodo siguiente (si sigue en vigencia).
        $returnTo = null;
        if ($scope === BudgetEditType::SCOPE_ONCE && $period !== null && $base->covers($period->next())) {
            $returnTo = $base->amountAt($period->next());
        }

        // Cómo queda el periodo en curso, si el cambio le afecta (también «desde»
        // un periodo cerrado): con el límite nuevo y, para compararlo, con el de
        // ahora (si ya contaba).
        $currentEffect = null;
        $touchesCurrent = $scope === BudgetEditType::SCOPE_ALL
            || ($period !== null && ($period->equals($current) || ($scope === BudgetEditType::SCOPE_FROM && $period->compare($current) < 0)));
        if ($touchesCurrent && $base->covers($current)) {
            [$spent, $recurring] = $this->evaluator->spentIn($budget, $current);
            $limit = (string) $new->amountAt($current);
            $wasLimit = $old->amountAt($current);
            $elapsed = $current->elapsedPercent($today);
            $currentEffect = [
                'period'  => $current,
                'spent'   => $spent,
                'limit'   => $limit,
                'was'     => $wasLimit,
                'percent' => BudgetRow::percentOf($spent, $limit),
                'elapsed' => $elapsed,
                'outcome' => BudgetEvaluator::liveOutcome($budget, $spent, $recurring, $limit, $elapsed),
                'before'  => $wasLimit === null ? null : BudgetEvaluator::liveOutcome($budget, $spent, $recurring, $wasLimit, $elapsed),
                'mark'    => BudgetRow::markOf($spent, $limit),
                'wasMark' => BudgetRow::wasMarkOf($spent, $limit, $wasLimit),
            ];
        }

        // Cambios que se pierden, además del que se sustituye (`was`, que se ve
        // tachado): con «desde», los que empiezan después de su periodo; con
        // «todo el historial», todos menos el primer rango (lo cuenta
        // `replaced`); con «solo», ninguno, porque después se vuelve al de antes.
        $discarded = array_values(array_filter($base->changes(), fn (AmountChange $change) => !$change->isFirst && match ($scope) {
            BudgetEditType::SCOPE_ALL  => true,
            BudgetEditType::SCOPE_FROM => $period !== null && $change->from->compare($period) > 0,
            default                    => false,
        }));

        // Con «todo el historial», los importes que se sustituyen, sin repetir,
        // si había más de uno: «(550 € y 600 €) por 1.200 €».
        $replaced = [];
        if ($scope === BudgetEditType::SCOPE_ALL && $discarded !== []) {
            foreach ($base->changes() as $change) {
                if (!\in_array($change->amount, $replaced, true)) {
                    $replaced[] = $change->amount;
                }
            }
        }

        // Qué periodos cerrados cambian de resultado, si el cambio llega a alguno
        // («todo el historial», o «solo» y «desde» un periodo cerrado; desde el
        // 14/12/2026): los que ya tenían uno y lo siguen teniendo con las fechas
        // nuevas. Los que entran con ellas los anuncia el resumen de las fechas.
        $flips = [];
        if ($scope === BudgetEditType::SCOPE_ALL || ($period !== null && $period->compare($current) < 0)) {
            foreach ($this->evaluator->closedHistory($budget, $today) as ['period' => $closed, 'spent' => $spent]) {
                if (!$base->covers($closed)) {
                    continue;
                }
                $before = BudgetEvaluator::isSuccess($budget, $spent, $old->amountAt($closed) ?? '0');
                $after = BudgetEvaluator::isSuccess($budget, $spent, $new->amountAt($closed) ?? '0');
                if ($before !== $after) {
                    $flips[] = ['period' => $closed, 'success' => $after];
                }
            }
        }

        return [
            'unchanged' => $new->equals($base),
            'scope'     => $scope,
            'period'    => $period,
            'amount'    => $amount,
            'was'       => $was !== null && bccomp($was, $amount, 2) !== 0 ? $was : null,
            'returnTo'  => $returnTo,
            'current'   => $currentEffect,
            'discarded' => $discarded,
            'replaced'  => $replaced,
            'flips'     => $flips,
        ];
    }

    /** El periodo, llevado dentro de las fechas de unos tramos: el primero o el último si cae fuera. */
    private static function within(BudgetPeriod $period, AmountSchedule $schedule): BudgetPeriod
    {
        if ($period->compare($schedule->first) < 0) {
            return $schedule->first;
        }

        return $schedule->last !== null && $period->compare($schedule->last) > 0 ? $schedule->last : $period;
    }

    /** El importe con su alcance, sobre unos tramos. */
    private static function withAmount(AmountSchedule $schedule, BudgetEdit $edit): AmountSchedule
    {
        $amount = (string) $edit->amount;
        $period = $edit->period;

        return match ($edit->scope) {
            BudgetEditType::SCOPE_ALL  => $schedule->applyAll($amount),
            BudgetEditType::SCOPE_ONCE => $schedule->applyOnce($period ?? throw new \InvalidArgumentException('Falta el periodo.'), $amount),
            BudgetEditType::SCOPE_FROM => $schedule->applyFrom($period ?? throw new \InvalidArgumentException('Falta el periodo.'), $amount),
            default => throw new \InvalidArgumentException(sprintf('Alcance no válido: %s', (string) $edit->scope)),
        };
    }
}
