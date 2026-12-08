<?php

namespace App\Form;

use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\Category;
use App\Enum\Frequency;
use App\Repository\CategoryRepository;
use App\Service\CategoryUsage;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Alta de un presupuesto (modal de la página Presupuestos).
 *
 * Sin data_class: el presupuesto no tiene campo de importe (son tramos) y su
 * vigencia se elige en periodos, así que lo crea BudgetController a partir de
 * estos datos.
 *
 * Inicio y fin se eligen por periodo: el valor es su fecha de inicio ('Y-m-d').
 * Van agrupados por año, salvo los anuales: cada opción ya es un año. Pueden ir hacia atrás hasta el 1 de enero del año anterior,
 * para poder rellenar entero el año pasado del dashboard.
 *
 * Qué periodos hay depende de la frecuencia: se pintan los de `frequency` (la
 * elegida) y los de todas van en `data-budget-periods` del desplegable de
 * frecuencia, para que budget-modal rehaga inicio y fin sin pedir nada al
 * servidor. Cada opción lleva en `data-anchor` la fecha que se intenta
 * conservar al cambiar de frecuencia: su inicio (hoy, si es el en curso) o, en
 * el fin, su último día.
 */
class BudgetType extends AbstractType
{
    /** Periodos después del en curso donde se puede empezar. */
    public const FUTURE_STARTS = 2;

    /** Periodos después del en curso donde se puede terminar. */
    public const FUTURE_ENDS = 11;

    public function __construct(
        private CategoryUsage $categoryUsage,
    ) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Frequency $frequency */
        $frequency = $options['frequency'];
        $today = $options['today'];
        $periods = self::periodOptions($today);
        $own = $periods['frequencies'][$frequency->value];
        $byKey = array_column($own['periods'], null, 0);
        $label = fn (string $key) => $byKey[$key][1] . ($key === $own['current'] ? ' (en curso)' : '');
        $year = fn (string $key) => substr($key, 0, 4);

        $builder
            ->add('type', ChoiceType::class, [
                'label' => 'Tipo',
                'choices' => [
                    'Límite de gasto' => Budget::TYPE_EXPENSE,
                    'Meta de ingreso' => Budget::TYPE_INCOME,
                ],
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'Importe',
                'input' => 'string',
                'currency' => $options['currency'],
                'constraints' => [new Assert\NotBlank(message: 'Indica un importe.'), new Assert\Positive(message: 'El importe tiene que ser mayor que 0.')],
                // Sin placeholder: lo pone el tema para el flotante (ver TransactionType).
                'attr' => [
                    'pattern' => '[0-9]+([.,][0-9]{1,2})?',
                    'inputmode' => 'decimal',
                ],
            ])
            ->add('scope', ChoiceType::class, [
                'label' => '¿Sobre qué?',
                'expanded' => true,
                'choices' => [
                    'Una categoría' => 'category',
                    'Toda la cuenta' => 'account',
                ],
                'choice_attr' => fn () => ['data-action' => 'budget-modal#toggleScope'],
            ])
            ->add('category', EntityType::class, [
                'label' => 'Categoría',
                'class' => Category::class,
                'choice_label' => 'name',
                'required' => false,
                'placeholder' => 'Elige una categoría',
                // Agrupa las categorías según el tipo elegido (ver TransactionType).
                'attr' => ['data-controller' => 'category-order'],
                'query_builder' => fn (CategoryRepository $repo) => $repo->createQueryBuilder('c')
                    ->where('c.account = :account')
                    ->andWhere('c.parent IS NULL')
                    ->setParameter('account', $options['account'])
                    ->orderBy('c.name', 'ASC'),
                'choice_attr' => fn (Category $category) => [
                    'data-used-as' => $this->categoryUsage->usedAs($options['account'], $category->getId()),
                ],
            ])
            ->add('frequency', EnumType::class, [
                'label' => 'Frecuencia',
                'class' => Frequency::class,
                'choices' => Frequency::forBudgets(),
                'choice_label' => fn (Frequency $f) => $f->label(),
                'attr' => [
                    'data-action' => 'budget-modal#changeFrequency',
                    'data-budget-periods' => json_encode($periods, JSON_UNESCAPED_UNICODE),
                ],
            ])
            ->add('start', ChoiceType::class, [
                'label' => 'Empieza en',
                'choices' => array_values(array_filter(array_keys($byKey), fn (string $key) => $key <= $own['lastStart'])),
                'choice_label' => $label,
                'group_by' => $own['grouped'] ? $year : null,
                'choice_attr' => fn (string $key) => ['data-anchor' => $key === $own['current'] ? $periods['today'] : $key],
                // Sin texto de ayuda desde el 08/12/2026 (claude/presupuestos.md §5.3); se deja por si vuelve.
                // 'help' => sprintf('Puede ser pasado, desde enero de %s: verás al momento cómo te habría ido. Cuenta el periodo entero.', $year($periods['earliest'])),
                'attr' => ['data-action' => 'budget-modal#anchor'],
            ])
            ->add('end', ChoiceType::class, [
                'label' => 'Termina en',
                'required' => false,
                'placeholder' => 'Sin fecha de fin',
                'choices' => array_keys($byKey),
                'choice_label' => $label,
                'group_by' => $own['grouped'] ? $year : null,
                'choice_attr' => fn (string $key) => ['data-anchor' => $byKey[$key][2]],
                // Sin texto de ayuda desde el 08/12/2026 (claude/presupuestos.md §5.3); se deja por si vuelve.
                // 'help' => 'Opcional. Para algo puntual, como «Regalos» solo en diciembre.',
                'attr' => ['data-action' => 'budget-modal#anchor'],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'currency' => 'EUR',
            'frequency' => Frequency::Monthly,
            'today' => new \DateTimeImmutable('today'),
            'constraints' => [new Assert\Callback(self::validate(...))],
        ]);
        $resolver->setRequired('account');
        $resolver->setAllowedTypes('account', Account::class);
        $resolver->setAllowedTypes('frequency', Frequency::class);
        $resolver->setAllowedTypes('today', \DateTimeImmutable::class);
    }

    /** Primer día desde el que se puede empezar: el 1 de enero del año anterior. */
    public static function earliestStart(\DateTimeImmutable $today): \DateTimeImmutable
    {
        return new \DateTimeImmutable(((int) $today->format('Y') - 1) . '-01-01');
    }

    /**
     * Periodos elegibles de cada frecuencia, del primero que empieza desde
     * earliestStart() hasta FUTURE_ENDS después del en curso. El inicio llega
     * solo hasta `lastStart`; el fin, hasta el último. Las semanas son las que
     * empiezan en ese rango (una semana es del año en que cae su lunes).
     *
     * @return array{
     *     today: string,
     *     earliest: string,
     *     frequencies: array<string, array{current: string, lastStart: string, grouped: bool, periods: list<array{0: string, 1: string, 2: string}>}>,
     * } periods: [inicio, etiqueta, último día]; grouped: si se agrupan por año
     */
    public static function periodOptions(\DateTimeImmutable $today): array
    {
        $earliest = self::earliestStart($today);
        $frequencies = [];
        foreach (Frequency::forBudgets() as $frequency) {
            $current = BudgetPeriod::containing($frequency, $today);
            $frequencies[$frequency->value] = [
                'current'   => $current->key(),
                'lastStart' => $current->offset(self::FUTURE_STARTS)->key(),
                'grouped'   => $frequency !== Frequency::Yearly,
                'periods'   => array_map(
                    fn (BudgetPeriod $p) => [$p->key(), $p->label(), $p->end->format('Y-m-d')],
                    BudgetPeriod::startingWithin($frequency, $earliest, $current->offset(self::FUTURE_ENDS)->start),
                ),
            ];
        }

        return ['today' => $today->format('Y-m-d'), 'earliest' => $earliest->format('Y-m-d'), 'frequencies' => $frequencies];
    }

    /** @param array<string, mixed>|null $data */
    public static function validate(?array $data, ExecutionContextInterface $context): void
    {
        if ($data === null) {
            return;
        }
        if (($data['scope'] ?? null) === 'category' && ($data['category'] ?? null) === null) {
            $context->buildViolation('Elige una categoría.')->atPath('[category]')->addViolation();
        }
        // Claves 'Y-m-d' de la misma frecuencia: se comparan como cadenas.
        $end = $data['end'] ?? null;
        if ($end !== null && $end !== '' && $end < (string) ($data['start'] ?? '')) {
            $context->buildViolation('El fin no puede ser anterior al inicio.')->atPath('[end]')->addViolation();
        }
    }
}
