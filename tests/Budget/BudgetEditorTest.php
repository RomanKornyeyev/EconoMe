<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetEdit;
use App\Budget\BudgetEditor;
use App\Budget\BudgetEvaluator;
use App\Budget\BudgetOutcome;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use App\Form\BudgetEditType;
use App\Repository\BudgetRepository;
use PHPUnit\Framework\TestCase;

/**
 * «Al guardar» del modal de edición (BudgetEditor::preview()), con el caso del
 * mockup del usuario: Alimentación, mensual desde enero de 2026, 550 € hasta
 * noviembre y 600 € desde diciembre; hoy, 8 de diciembre, con 950 € gastados
 * (se ha pasado) y 696 € en noviembre (se pasó). Lo llevado lo da un
 * BudgetEvaluator simulado: aquí se prueba qué se compara con qué.
 */
class BudgetEditorTest extends TestCase
{
    private const TODAY = '2026-12-08';

    private BudgetEditor $editor;
    private Budget $budget;

    protected function setUp(): void
    {
        $evaluator = $this->createStub(BudgetEvaluator::class);
        $evaluator->method('spentIn')->willReturn(['950.00', '0.00']);
        $evaluator->method('closedHistory')->willReturn(array_map(
            fn (int $month) => ['period' => self::month(sprintf('2026-%02d-01', $month)), 'spent' => $month === 11 ? '696.00' : '400.00'],
            range(1, 11),
        ));
        $this->editor = new BudgetEditor($this->createStub(BudgetRepository::class), $evaluator);

        $account = $this->createStub(Account::class);
        $account->method('getCurrency')->willReturn('EUR');
        $this->budget = new Budget($account, $this->createStub(User::class), Budget::TYPE_EXPENSE, Frequency::Monthly, null,
            new AmountSchedule(self::month('2026-01-01'), null, ['2026-01-01' => '550.00', '2026-12-01' => '600.00']));
    }

    private static function month(string $date): BudgetPeriod
    {
        return BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable($date));
    }

    /** La edición con las fechas de siempre (o las que se digan) y, si se da, el importe. */
    private function preview(?string $amount = null, ?string $scope = null, ?string $period = null, ?string $last = null): array
    {
        $edit = new BudgetEdit(self::month('2026-01-01'), $last === null ? null : self::month($last), $amount, $scope, $period === null ? null : self::month($period));

        return $this->editor->preview($this->budget, $edit, new \DateTimeImmutable(self::TODAY));
    }

    public function testDesdeElMesEnCursoSubeElLimiteYDejaDePasarse(): void
    {
        $change = $this->preview('1200', BudgetEditType::SCOPE_FROM, '2026-12-01')['change'];

        $this->assertSame('1200.00', $change['amount']);
        $this->assertSame('600.00', $change['was'], 'sustituye a los 600 € de diciembre');
        $this->assertSame([], $change['discarded'], 'el cambio de diciembre es el que se sustituye, no uno que se pierde');

        $current = $change['current'];
        $this->assertSame(['1200.00', '600.00', 79], [$current['limit'], $current['was'], $current['percent']]);
        $this->assertSame(BudgetOutcome::Over, $current['before'], 'con 600 € se ha pasado');
        $this->assertSame(BudgetOutcome::Fast, $current['outcome'], 'con 1.200 €, el 79 % el día 8: va rápido');
        $this->assertSame([100.0, 50.0], [$current['mark'], $current['wasMark']], 'el límite al final y el de antes a la mitad');
    }

    public function testDesdeUnMesFuturoNoTocaElEnCursoYDescartaLosPosteriores(): void
    {
        $this->budget->applySchedule(new AmountSchedule(self::month('2026-01-01'), null, ['2026-01-01' => '550.00', '2026-12-01' => '600.00', '2027-03-01' => '650.00']));
        $change = $this->preview('700', BudgetEditType::SCOPE_FROM, '2027-02-01')['change'];

        $this->assertSame('600.00', $change['was']);
        $this->assertNull($change['current']);
        $this->assertSame(['650.00'], array_map(fn ($c) => $c->amount, $change['discarded']), 'se pierde el de marzo');
    }

    public function testSoloUnMesVuelveDespuesYNoPierdeNada(): void
    {
        $change = $this->preview('1200', BudgetEditType::SCOPE_ONCE, '2026-12-01')['change'];

        $this->assertSame(['600.00', '600.00'], [$change['was'], $change['returnTo']]);
        $this->assertSame([], $change['discarded']);
    }

    public function testTodoElHistorialSustituyeSusImportesYCambiaElPasado(): void
    {
        $change = $this->preview('1200', BudgetEditType::SCOPE_ALL)['change'];

        $this->assertSame('600.00', $change['was'], 'el de ahora (diciembre)');
        $this->assertSame(['550.00', '600.00'], $change['replaced']);
        $this->assertSame(['2026-11-01'], array_map(fn ($flip) => $flip['period']->key(), $change['flips']), 'noviembre pasa a cumplido');
        $this->assertTrue($change['flips'][0]['success']);
    }

    public function testDesdeUnMesCerradoCambiaElPasadoYElEnCurso(): void
    {
        $change = $this->preview('700', BudgetEditType::SCOPE_FROM, '2026-11-01')['change'];

        $this->assertSame('550.00', $change['was'], 'sustituye a los 550 € de noviembre');
        $this->assertSame(['2026-11-01'], array_map(fn ($flip) => $flip['period']->key(), $change['flips']), 'noviembre (696 €) pasa a cumplido');
        $this->assertSame(['700.00', '600.00'], [$change['current']['limit'], $change['current']['was']], 'diciembre también queda en 700 €');
        $this->assertSame(['600.00'], array_map(fn ($c) => $c->amount, $change['discarded']), 'se pierde el de diciembre');
    }

    public function testSoloUnMesCerradoNoTocaElEnCurso(): void
    {
        $change = $this->preview('700', BudgetEditType::SCOPE_ONCE, '2026-11-01')['change'];

        $this->assertSame(['2026-11-01'], array_map(fn ($flip) => $flip['period']->key(), $change['flips']));
        $this->assertNull($change['current'], 'diciembre sigue con sus 600 €');

        $this->assertSame([], $this->preview('700', BudgetEditType::SCOPE_ONCE, '2026-10-01')['change']['flips'], 'octubre (400 €) ya estaba cumplido');
    }

    public function testTodoElHistorialConUnSoloImporteNoSustituyeNadaMas(): void
    {
        $this->budget->applySchedule(new AmountSchedule(self::month('2026-01-01'), null, ['2026-01-01' => '600.00']));
        $change = $this->preview('1200', BudgetEditType::SCOPE_ALL)['change'];

        $this->assertSame([], $change['replaced']);
        $this->assertSame('600.00', $change['was']);
    }

    public function testMismoImporteNoCambiaNada(): void
    {
        $preview = $this->preview('600', BudgetEditType::SCOPE_FROM, '2026-12-01');

        $this->assertTrue($preview['unchanged']);
        $this->assertTrue($preview['change']['unchanged']);
        $this->assertNull($preview['change']['was'], 'sin nada que tachar');
    }

    public function testSoloLasFechas(): void
    {
        $preview = $this->preview(last: '2026-12-01');

        $this->assertNull($preview['change']);
        $this->assertTrue($preview['validity']->endChanged);
        $this->assertFalse($preview['unchanged']);
    }
}
