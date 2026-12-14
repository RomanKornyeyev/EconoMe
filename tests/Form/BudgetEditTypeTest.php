<?php

namespace App\Tests\Form;

use App\Budget\AmountSchedule;
use App\Budget\BudgetEdit;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use App\Form\BudgetEditType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

/**
 * Editar un presupuesto: fechas siempre e importe opcional; con importe, el
 * alcance y, salvo con «todo el historial», un periodo dentro de las fechas.
 * Con el formulario y la validación reales.
 */
class BudgetEditTypeTest extends TestCase
{
    private const TODAY = '2026-11-11';

    private function budget(string $start = '2026-01-01', ?string $end = null, Frequency $frequency = Frequency::Monthly): Budget
    {
        $account = $this->createStub(Account::class);
        $account->method('getCurrency')->willReturn('EUR');
        $first = BudgetPeriod::containing($frequency, new \DateTimeImmutable($start));
        $last = $end === null ? null : BudgetPeriod::containing($frequency, new \DateTimeImmutable($end));

        return new Budget($account, $this->createStub(User::class), Budget::TYPE_EXPENSE, $frequency, null,
            new AmountSchedule($first, $last, [$first->key() => '500']));
    }

    /** Mensual desde enero de 2026 sin fin (salvo otro); hoy, 11 de noviembre: se ofrecen nov 2026 y siguientes. */
    private function submit(array $data, ?Budget $budget = null): FormInterface
    {
        $budget ??= $this->budget();
        $form = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()
            ->create(BudgetEditType::class, null, ['budget' => $budget, 'today' => new \DateTimeImmutable(self::TODAY)]);
        $form->submit($data + ['start' => $budget->firstPeriod()->key(), 'end' => $budget->lastPeriod()?->key() ?? '']);

        return $form;
    }

    /** @return list<string> */
    private static function errors(FormInterface $form, string $child): array
    {
        return array_map(fn ($error) => $error->getMessage(), iterator_to_array($form->get($child)->getErrors()));
    }

    public function testDesdeUnPeriodoValido(): void
    {
        $form = $this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2026-11-01']);

        $this->assertTrue($form->isValid());
        $this->assertSame('2026-11-01', $form->getData()['period']);
    }

    public function testTodoElHistorialNoNecesitaPeriodo(): void
    {
        $this->assertTrue($this->submit(['amount' => '450', 'scope' => 'all'])->isValid());
    }

    public function testSoloYDesdeNecesitanElPeriodo(): void
    {
        foreach (['once', 'from'] as $scope) {
            $form = $this->submit(['amount' => '450', 'scope' => $scope]);

            $this->assertFalse($form->isValid(), $scope);
            $this->assertSame(['Elige el periodo.'], self::errors($form, 'period'), $scope);
        }
    }

    public function testConImporteElAlcanceEsObligatorio(): void
    {
        $form = $this->submit(['amount' => '450', 'period' => '2026-11-01']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['Elige a qué periodos se aplica.'], self::errors($form, 'scope'));
    }

    /** Hasta el 14/12/2026 no se ofrecía ningún periodo cerrado; ahora, los del alta. */
    public function testAntesDelAnoAnteriorNoSeOfrece(): void
    {
        $this->assertFalse($this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2024-12-01'])->isValid());
    }

    public function testSoloLasFechasSinImporte(): void
    {
        $form = $this->submit(['start' => '2025-06-01', 'end' => '2026-12-01', 'scope' => 'from', 'period' => '2026-11-01']);

        $this->assertTrue($form->isValid());
        $this->assertNull($form->getData()['amount']);
    }

    public function testSinCambiarNadaPideElImporteOLasFechas(): void
    {
        $form = $this->submit(['scope' => 'from', 'period' => '2026-11-01']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['Escribe el importe nuevo o cambia las fechas.'], self::errors($form, 'amount'));
    }

    public function testElFinNoPuedeSerAnteriorAlInicio(): void
    {
        $form = $this->submit(['start' => '2026-06-01', 'end' => '2026-05-01']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['El fin no puede ser anterior al inicio.'], self::errors($form, 'end'));
    }

    public function testElPeriodoTieneQueCaerDentroDeLasFechasNuevas(): void
    {
        $form = $this->submit(['end' => '2026-11-01', 'amount' => '450', 'scope' => 'from', 'period' => '2026-12-01']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['Ese periodo queda fuera de las fechas elegidas.'], self::errors($form, 'period'));
    }

    public function testAlQuitarElFinSePuedeUsarUnPeriodoPosteriorAlQueTenia(): void
    {
        $budget = $this->budget('2026-01-01', '2026-11-30');
        $this->assertArrayHasKey('Febrero 2027', BudgetEditType::periodChoices($budget, new \DateTimeImmutable(self::TODAY)), 'no se recorta por el fin guardado');

        $this->assertTrue($this->submit(['end' => '', 'amount' => '450', 'scope' => 'from', 'period' => '2027-02-01'], $budget)->isValid());
        $this->assertFalse($this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2027-02-01'], $budget)->isValid(), 'con el fin de antes, no');
    }

    public function testRangoDeFechas(): void
    {
        $today = new \DateTimeImmutable(self::TODAY);
        $keys = fn (array $periods) => array_map(fn (BudgetPeriod $p) => $p->key(), $periods);

        $choices = BudgetEditType::validityChoices($this->budget(), $today);
        $this->assertSame('2025-01-01', $keys($choices['start'])[0], 'desde el 1 de enero del año anterior, como en el alta');
        $this->assertSame('2027-01-01', $keys($choices['start'])[array_key_last($choices['start'])], 'el en curso y dos más');
        $this->assertSame('2027-10-01', $keys($choices['end'])[array_key_last($choices['end'])], 'el fin, hasta 11 después del en curso');

        $old = BudgetEditType::validityChoices($this->budget('2024-03-01', '2024-08-31'), $today);
        $this->assertSame('2024-03-01', $keys($old['start'])[0], 'uno que empezó antes se puede quedar donde está');
        $this->assertSame('2024-03-01', $keys($old['end'])[0]);

        $weekly = BudgetEditType::validityChoices($this->budget('2026-11-02', null, Frequency::Weekly), $today);
        $this->assertSame('2025-01-06', $keys($weekly['start'])[0], 'la semana del 30 dic 2024 es de 2024');
    }

    public function testPeriodosDelImporteDeUnoQueAunNoHaEmpezado(): void
    {
        $choices = array_values(BudgetEditType::periodChoices($this->budget('2027-01-01'), new \DateTimeImmutable(self::TODAY)));

        $this->assertSame('2025-01-01', $choices[0], 'desde el 1 de enero del año anterior, como el alta: se puede adelantar el inicio en el mismo envío');
        $this->assertSame('2027-12-01', $choices[array_key_last($choices)], '12 desde el primero editable');
    }

    public function testElImportePuedeCambiarEnUnPeriodoCerrado(): void
    {
        $today = new \DateTimeImmutable(self::TODAY);
        $choices = array_values(BudgetEditType::periodChoices($this->budget(), $today));
        $this->assertSame('2025-01-01', $choices[0], 'los cerrados también, desde el 14/12/2026');
        $this->assertSame('2024-03-01', array_values(BudgetEditType::periodChoices($this->budget('2024-03-01'), $today))[0], 'uno que empezó antes, desde su inicio');

        $this->assertTrue($this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2026-03-01'])->isValid());
        $this->assertTrue($this->submit(['amount' => '450', 'scope' => 'once', 'period' => '2026-03-01'])->isValid());
        $this->assertFalse($this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2025-06-01'])->isValid(), 'pero no antes del inicio');
    }

    public function testDatosIniciales(): void
    {
        $today = new \DateTimeImmutable(self::TODAY);

        $this->assertSame(
            ['start' => '2026-01-01', 'end' => null, 'scope' => 'from', 'period' => '2026-11-01'],
            BudgetEditType::initialData($this->budget(), $today),
        );
        $ended = BudgetEditType::initialData($this->budget('2026-06-01', '2026-07-31'), $today);
        $this->assertSame(['2026-06-01', '2026-07-01', 'all'], [$ended['start'], $ended['end'], $ended['scope']], 'si ya terminó, «todo el historial»');
    }

    public function testLaEdicionQueSaleDelFormulario(): void
    {
        $budget = $this->budget();

        $dates = BudgetEdit::fromForm($budget, $this->submit(['start' => '2025-06-01', 'end' => '2026-12-01', 'scope' => 'from', 'period' => '2026-11-01'])->getData());
        $this->assertSame(['2025-06-01', '2026-12-01', null, null, null], [$dates->first->key(), $dates->last?->key(), $dates->amount, $dates->scope, $dates->period]);
        $this->assertTrue($dates->changesDates($budget));

        $all = BudgetEdit::fromForm($budget, $this->submit(['amount' => '450', 'scope' => 'all', 'period' => '2026-11-01'])->getData());
        $this->assertSame(['450.00', 'all', null], [$all->amount, $all->scope, $all->period]);
        $this->assertFalse($all->changesDates($budget));

        $from = BudgetEdit::fromForm($budget, $this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2026-12-01'])->getData());
        $this->assertSame('2026-12-01', $from->period?->key());
    }
}
