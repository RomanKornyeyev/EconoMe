<?php

namespace App\Tests\Form;

use App\Budget\AmountSchedule;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use App\Form\BudgetAmountType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

/**
 * Cambio de importe: el alcance siempre, y el periodo salvo con «todo el
 * historial». Con el formulario y la validación reales.
 */
class BudgetAmountTypeTest extends TestCase
{
    /** Mensual desde enero de 2026; hoy, 11 de noviembre: se ofrecen nov 2026 y siguientes. */
    private function submit(array $data): FormInterface
    {
        $account = $this->createStub(Account::class);
        $account->method('getCurrency')->willReturn('EUR');
        $first = BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable('2026-01-01'));
        $budget = new Budget($account, $this->createStub(User::class), Budget::TYPE_EXPENSE, Frequency::Monthly, null,
            new AmountSchedule($first, null, [$first->key() => '500']));

        $form = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()
            ->create(BudgetAmountType::class, null, ['budget' => $budget, 'today' => new \DateTimeImmutable('2026-11-11')]);
        $form->submit($data);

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

    public function testElAlcanceEsObligatorio(): void
    {
        $form = $this->submit(['amount' => '450', 'period' => '2026-11-01']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['Elige a qué periodos se aplica.'], self::errors($form, 'scope'));
    }

    public function testUnPeriodoCerradoNoSeOfrece(): void
    {
        $this->assertFalse($this->submit(['amount' => '450', 'scope' => 'from', 'period' => '2026-10-01'])->isValid());
    }
}
