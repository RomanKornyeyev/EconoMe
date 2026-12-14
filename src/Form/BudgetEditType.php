<?php

namespace App\Form;

use App\Budget\BudgetPeriod;
use App\Entity\Budget;
use App\Enum\Frequency;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Editar un presupuesto (modal de edición): sus fechas y su importe, con sus
 * tres alcances (solo un periodo, desde un periodo o todo el historial).
 *
 * Las fechas se eligen por periodo, como en el alta (BudgetType): el valor es
 * la clave 'Y-m-d' de su primer día. El rango es el del alta, salvo que el
 * presupuesto ya empezara antes: entonces se puede dejar donde está o moverlo
 * hacia delante, pero no más atrás (validityChoices()).
 *
 * El importe es opcional: vacío, solo cambian las fechas. Empieza vacío, con el
 * vigente como placeholder (lo pone la plantilla): relleno, el resumen
 * anunciaría cambios antes de tocar nada. Con importe hacen falta el alcance
 * y, salvo con «todo el historial», el periodo, que tiene que caer dentro de
 * las fechas elegidas (validate()). «Solo» y «desde» ofrecen, como el alta,
 * desde el 1 de enero del año anterior (o el inicio, si es anterior): también
 * los cerrados, desde el 14/12/2026 (antes, del en curso en adelante).
 * budget-modal desactiva los que quedan fuera de las fechas al cambiarlas.
 */
class BudgetEditType extends AbstractType
{
    public const SCOPE_ONCE = 'once';
    public const SCOPE_FROM = 'from';
    public const SCOPE_ALL = 'all';

    /** Hasta dónde llegan los periodos del importe: este número, contando desde el en curso (o el inicial, si aún no ha empezado). */
    public const PERIOD_CHOICES = 12;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Budget $budget */
        $budget = $options['budget'];
        $today = $options['today'];
        $current = $budget->periodAt($today);
        $validity = self::validityChoices($budget, $today);
        $label = fn (BudgetPeriod $period) => ucfirst($period->label()) . ($period->equals($current) ? ' (en curso)' : '');
        $byKey = fn (array $periods) => array_combine(array_map(fn (BudgetPeriod $p) => $p->key(), $periods), $periods);
        $starts = $byKey($validity['start']);
        $ends = $byKey($validity['end']);
        $year = $budget->getFrequency() === Frequency::Yearly ? null : fn (string $key) => substr($key, 0, 4);
        $sync = ['data-action' => 'budget-modal#syncPeriods'];

        $builder
            ->add('start', ChoiceType::class, [
                'label' => 'Empieza en',
                'choices' => array_keys($starts),
                'choice_label' => fn (string $key) => $label($starts[$key]),
                'group_by' => $year,
                'constraints' => [new Assert\NotBlank(message: 'Elige cuándo empieza.')],
                // Sin texto de ayuda desde el 08/12/2026 (claude/presupuestos.md §5.3); se deja por si vuelve.
                // 'help' => sprintf('Puede ser pasado, desde %s.', $validity['start'][0]->labelWithArticle()),
                'attr' => $sync,
            ])
            ->add('end', ChoiceType::class, [
                'label' => 'Termina en',
                'required' => false,
                'placeholder' => 'Sin fecha de fin',
                'choices' => array_keys($ends),
                'choice_label' => fn (string $key) => $label($ends[$key]),
                'group_by' => $year,
                // Sin texto de ayuda desde el 08/12/2026 (claude/presupuestos.md §5.3); se deja por si vuelve.
                // 'help' => 'Para dejar de usarlo, elige el periodo en curso.',
                'attr' => $sync,
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'Nuevo importe',
                'required' => false,
                'input' => 'string',
                'currency' => $budget->getAccount()->getCurrency(),
                'constraints' => [new Assert\Positive(message: 'El importe tiene que ser mayor que 0.')],
                // Sin texto de ayuda desde el 08/12/2026 (claude/presupuestos.md §5.3); se deja por si vuelve.
                // 'help' => 'Déjalo vacío para cambiar solo las fechas.',
                'attr' => [
                    'pattern' => '[0-9]+([.,][0-9]{1,2})?',
                    'inputmode' => 'decimal',
                    'autocomplete' => 'off',
                ],
            ])
            // En el orden del control segmentado del modal, que pone sus propios
            // rótulos con la frecuencia («Desde un mes», «Solo una semana»).
            ->add('scope', ChoiceType::class, [
                'label' => '¿A qué periodos se aplica?',
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
                'choices' => [
                    'Desde un periodo en adelante' => self::SCOPE_FROM,
                    'Solo un periodo' => self::SCOPE_ONCE,
                    'Todo el historial' => self::SCOPE_ALL,
                ],
            ])
            ->add('period', ChoiceType::class, [
                'label' => 'Periodo',
                'required' => false,
                'placeholder' => false,
                'choices' => self::periodChoices($budget, $today),
                'group_by' => $year,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'today' => new \DateTimeImmutable('today'),
            // Perezoso: la validación necesita el presupuesto (¿ha cambiado algo?).
            // Se lee aquí: fuera de esta closure, $options ya no se puede consultar.
            'constraints' => function (Options $options): array {
                $budget = $options['budget'];

                return [new Assert\Callback(fn (?array $data, ExecutionContextInterface $context) => self::validate($data, $context, $budget))];
            },
        ]);
        $resolver->setRequired('budget');
        $resolver->setAllowedTypes('budget', Budget::class);
        $resolver->setAllowedTypes('today', \DateTimeImmutable::class);
    }

    /**
     * Datos iniciales: las fechas del presupuesto y, para el importe, «desde» el
     * primer periodo editable. Si ya terminó no le queda ninguno: «todo el
     * historial».
     *
     * @return array<string, mixed>
     */
    public static function initialData(Budget $budget, \DateTimeImmutable $today): array
    {
        return [
            'start'  => $budget->firstPeriod()->key(),
            'end'    => $budget->lastPeriod()?->key(),
            'scope'  => $budget->hasEnded($today) ? self::SCOPE_ALL : self::SCOPE_FROM,
            'period' => self::firstEditable($budget, $today)->key(),
        ];
    }

    /**
     * - El fin, no antes del inicio.
     * - Algo tiene que cambiar: las fechas o el importe.
     * - Con importe: el alcance y, con «solo» o «desde», el periodo, dentro de
     *   las fechas elegidas. Sin esto, un envío sin periodo llegaba al
     *   controlador como `new \DateTimeImmutable(null)`, que PHP toma como hoy.
     *
     * Las claves 'Y-m-d' son de la misma frecuencia: se comparan como cadenas.
     *
     * @param array<string, mixed>|null $data
     */
    public static function validate(?array $data, ExecutionContextInterface $context, Budget $budget): void
    {
        if ($data === null || ($data['start'] ?? null) === null) {
            return;
        }
        $start = (string) $data['start'];
        $end = $data['end'] ?? null;

        if ($end !== null && $end < $start) {
            $context->buildViolation('El fin no puede ser anterior al inicio.')->atPath('[end]')->addViolation();
            return;
        }

        if (($data['amount'] ?? null) === null) {
            if ($start === $budget->firstPeriod()->key() && $end === $budget->lastPeriod()?->key()) {
                $context->buildViolation('Escribe el importe nuevo o cambia las fechas.')->atPath('[amount]')->addViolation();
            }
            return;
        }

        $scope = $data['scope'] ?? null;
        if ($scope === null) {
            $context->buildViolation('Elige a qué periodos se aplica.')->atPath('[scope]')->addViolation();
            return;
        }
        if ($scope === self::SCOPE_ALL) {
            return;
        }

        $period = $data['period'] ?? null;
        if ($period === null) {
            $context->buildViolation('Elige el periodo.')->atPath('[period]')->addViolation();
        } elseif ($period < $start || ($end !== null && $period > $end)) {
            $context->buildViolation('Ese periodo queda fuera de las fechas elegidas.')->atPath('[period]')->addViolation();
        }
    }

    /** Primer periodo editable con «solo» o «desde»: el en curso, o el inicial si aún no ha empezado. */
    public static function firstEditable(Budget $budget, \DateTimeImmutable $today): BudgetPeriod
    {
        $current = $budget->periodAt($today);

        return $current->compare($budget->firstPeriod()) >= 0 ? $current : $budget->firstPeriod();
    }

    /**
     * Periodos para «solo» y «desde»: del primero que se puede elegir como
     * inicio (earliest()) a PERIOD_CHOICES después del primero editable. Sin
     * recortar por las fechas guardadas, que se pueden cambiar en el mismo
     * envío: los de fuera los desactiva budget-modal y los rechaza validate().
     *
     * @return array<string, string> etiqueta => clave del periodo ('Y-m-d')
     */
    public static function periodChoices(Budget $budget, \DateTimeImmutable $today): array
    {
        $current = $budget->periodAt($today);
        $last = self::firstEditable($budget, $today)->offset(self::PERIOD_CHOICES - 1);
        $choices = [];
        for ($period = self::earliest($budget, $today); $period->compare($last) <= 0; $period = $period->next()) {
            $choices[ucfirst($period->label()) . ($period->equals($current) ? ' (en curso)' : '')] = $period->key();
        }

        return $choices;
    }

    /**
     * Periodos elegibles para empezar y terminar: los del alta
     * (BudgetType::periodOptions(): del 1 de enero del año anterior a unos pocos
     * después del en curso), ampliados para que quepan las fechas que ya tiene.
     *
     * @return array{start: list<BudgetPeriod>, end: list<BudgetPeriod>}
     */
    public static function validityChoices(Budget $budget, \DateTimeImmutable $today): array
    {
        $frequency = $budget->getFrequency();
        $current = $budget->periodAt($today);
        $first = $budget->firstPeriod();
        $last = $budget->lastPeriod();
        $from = self::earliest($budget, $today);

        $lastStart = $current->offset(BudgetType::FUTURE_STARTS);
        $lastStart = $first->compare($lastStart) > 0 ? $first : $lastStart;
        $lastEnd = $current->offset(BudgetType::FUTURE_ENDS);
        $lastEnd = $last !== null && $last->compare($lastEnd) > 0 ? $last : $lastEnd;

        return [
            'start' => BudgetPeriod::overlapping($frequency, $from->start, $lastStart->start),
            'end'   => BudgetPeriod::overlapping($frequency, $from->start, $lastEnd->start),
        ];
    }

    /**
     * El primer periodo que se ofrece: el primero del alta (desde el 1 de enero
     * del año anterior) o, si el presupuesto empezó antes, su inicio.
     */
    private static function earliest(Budget $budget, \DateTimeImmutable $today): BudgetPeriod
    {
        $earliestDay = BudgetType::earliestStart($today);
        $earliest = BudgetPeriod::containing($budget->getFrequency(), $earliestDay);
        if ($earliest->start < $earliestDay) {
            $earliest = $earliest->next(); // una semana es del año en que cae su lunes
        }
        $first = $budget->firstPeriod();

        return $first->compare($earliest) < 0 ? $first : $earliest;
    }
}
