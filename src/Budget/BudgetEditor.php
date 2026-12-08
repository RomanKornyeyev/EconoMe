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
 * El resumen («Qué va a pasar») se calcula aquí, en el servidor, con el mismo
 * AmountSchedule que luego guarda: así la lógica de tramos no se duplica en JS.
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
     * Qué va a pasar si se aplica la edición: datos para budget/_preview.html.twig.
     *
     *  - validity: qué cambia con las fechas (null si no cambian), y
     *    addsClosed: si entran periodos ya cerrados, que se evalúan al momento.
     *  - change: qué cambia con el importe, sobre las fechas nuevas (null sin
     *    importe). `unchanged` si el importe no cambia ningún tramo;
     *    closedCount y flips, de los periodos cerrados que ya tenían resultado.
     *  - unchanged: la edición entera no cambia nada.
     *
     * @return array{
     *     unchanged: bool,
     *     validity: ?ValidityChange,
     *     addsClosed: bool,
     *     change: ?array{
     *         unchanged: bool,
     *         scope: string,
     *         first: BudgetPeriod,
     *         period: ?BudgetPeriod,
     *         amount: string,
     *         returnTo: ?string,
     *         current: ?array{period: BudgetPeriod, spent: string, outcome: BudgetOutcome, percent: int, elapsed: int},
     *         discarded: list<AmountChange>,
     *         flips: list<array{period: BudgetPeriod, success: bool}>,
     *         closedCount: int,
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
     * La parte del importe de «Qué va a pasar». `base` son los tramos con las
     * fechas ya cambiadas, sobre los que se aplica el importe (`new`); `old`, los
     * guardados, con los que se compara lo ya cerrado.
     *
     * @return array<string, mixed> ver preview()
     */
    private function amountPreview(Budget $budget, AmountSchedule $old, AmountSchedule $base, AmountSchedule $new, BudgetEdit $edit, \DateTimeImmutable $today): array
    {
        $scope = (string) $edit->scope;
        $period = $edit->period;
        $current = $budget->periodAt($today);

        // «Solo»: a qué importe se vuelve en el periodo siguiente (si sigue en vigencia).
        $returnTo = null;
        if ($scope === BudgetEditType::SCOPE_ONCE && $period !== null && $base->covers($period->next())) {
            $returnTo = $base->amountAt($period->next());
        }

        // Cómo queda el periodo en curso, si el cambio le afecta.
        $currentEffect = null;
        $touchesCurrent = $scope === BudgetEditType::SCOPE_ALL || ($period !== null && $period->equals($current));
        if ($touchesCurrent && $base->covers($current)) {
            [$spent, $recurring] = $this->evaluator->spentIn($budget, $current);
            $limit = (string) $new->amountAt($current);
            $elapsed = $current->elapsedPercent($today);
            $currentEffect = [
                'period'  => $current,
                'spent'   => $spent,
                'percent' => (int) round((float) $spent / (float) $limit * 100),
                'elapsed' => $elapsed,
                'outcome' => BudgetEvaluator::liveOutcome($budget, $spent, $recurring, $limit, $elapsed),
            ];
        }

        // Cambios que se pierden (el primer rango nunca: lo sustituye el propio cambio).
        $discarded = array_values(array_filter($base->changes(), fn (AmountChange $change) => !$change->isFirst && match ($scope) {
            BudgetEditType::SCOPE_ALL  => true,
            BudgetEditType::SCOPE_FROM => $period !== null && $change->from->compare($period) >= 0,
            default                    => $period !== null && $change->from->equals($period),
        }));

        // Con «todo el historial», qué periodos cerrados cambian de resultado: los
        // que ya tenían uno y lo siguen teniendo con las fechas nuevas. Los que
        // entran con ellas los anuncia el resumen de las fechas.
        $flips = [];
        $closedCount = 0;
        if ($scope === BudgetEditType::SCOPE_ALL) {
            foreach ($this->evaluator->closedHistory($budget, $today) as ['period' => $closed, 'spent' => $spent]) {
                if (!$base->covers($closed)) {
                    continue;
                }
                $closedCount++;
                $before = BudgetEvaluator::isSuccess($budget, $spent, $old->amountAt($closed) ?? '0');
                $after = BudgetEvaluator::isSuccess($budget, $spent, (string) $edit->amount);
                if ($before !== $after) {
                    $flips[] = ['period' => $closed, 'success' => $after];
                }
            }
        }

        return [
            'unchanged'   => $new->equals($base),
            'scope'       => $scope,
            'first'       => $base->first,
            'period'      => $period,
            'amount'      => bcadd((string) $edit->amount, '0', 2),
            'returnTo'    => $returnTo,
            'current'     => $currentEffect,
            'discarded'   => $discarded,
            'flips'       => $flips,
            'closedCount' => $closedCount,
        ];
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
