<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetLabels;
use App\Budget\BudgetOutcome;
use App\Budget\BudgetPanel;
use App\Budget\BudgetPeriod;
use App\Budget\BudgetRow;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\Category;
use App\Entity\User;
use App\Enum\Frequency;
use App\Service\MoneyFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Textos de cómo va un presupuesto: una prueba por situación y por pantalla.
 * Fijan los textos que había en las plantillas antes de moverlos a
 * BudgetLabels; si uno cambia, que sea a propósito.
 */
class BudgetLabelsTest extends TestCase
{
    private BudgetLabels $labels;

    protected function setUp(): void
    {
        $this->labels = new BudgetLabels(new MoneyFormatter());
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function budget(string $type = Budget::TYPE_EXPENSE, Frequency $frequency = Frequency::Monthly, ?string $category = 'Alimentación'): Budget
    {
        $account = $this->createStub(Account::class);
        $account->method('getCurrency')->willReturn('EUR');
        $categoryStub = null;
        if ($category !== null) {
            $categoryStub = $this->createStub(Category::class);
            $categoryStub->method('getName')->willReturn($category);
        }
        $first = BudgetPeriod::containing($frequency, new \DateTimeImmutable('2026-01-01'));

        return new Budget($account, $this->createStub(User::class), $type, $frequency, $categoryStub, new AmountSchedule($first, null, [$first->key() => '500']));
    }

    private static function period(string $date, Frequency $frequency = Frequency::Monthly): BudgetPeriod
    {
        return BudgetPeriod::containing($frequency, new \DateTimeImmutable($date));
    }

    /** Fila de un periodo (noviembre 2026 si no se dice otro). */
    private function row(Budget $budget, BudgetOutcome $outcome, array $args = []): BudgetRow
    {
        $period = $args['period'] ?? self::period('2026-11-11');
        unset($args['period']);

        // $args primero: con «+» gana la izquierda, y lo que pasa cada caso manda.
        return new BudgetRow(...$args + ['budget' => $budget, 'outcome' => $outcome, 'from' => $period, 'to' => $period, 'limit' => '500.00']);
    }

    /** Fila resumen con los periodos que fallaron. */
    private function summary(Budget $budget, BudgetOutcome $outcome, int $met, int $closed, array $failed = []): BudgetRow
    {
        $period = self::period('2026-01-01', $budget->getFrequency());

        return new BudgetRow(budget: $budget, outcome: $outcome, from: $period, to: $period, summary: true, met: $met, closed: $closed, failed: $failed);
    }

    /** Segmento semanal de una tira, sin importes: para los que solo miran el estado. */
    private static function segment(string $week, string $state): array
    {
        return ['period' => self::period($week, Frequency::Weekly), 'state' => $state, 'spent' => '0.00', 'limit' => '0.00', 'outcome' => null, 'fill' => null, 'mark' => null];
    }

    private static function panel(string $tense, bool $yearView, string $label, array $rows, int $budgetCount = 3, string $today = '2026-11-11'): BudgetPanel
    {
        return new BudgetPanel($tense, $yearView, $label, $rows, $budgetCount, new \DateTimeImmutable($today));
    }

    // ── Etiqueta y tooltip de un periodo ──────────────────────────────────

    public function testTeHasPasado(): void
    {
        $row = $this->row($this->budget(), BudgetOutcome::Over, ['spent' => '526.00', 'elapsed' => 37, 'daysLeft' => 20]);
        $this->assertSame(['pill' => '+26 €', 'tip' => 'Te has pasado · quedan 20 días'], $this->labels->situation($row));

        $lastDay = $this->row($this->budget(), BudgetOutcome::Over, ['spent' => '696.00', 'limit' => '550.00', 'elapsed' => 100, 'daysLeft' => 1]);
        $this->assertSame(['pill' => '+146 €', 'tip' => 'Te has pasado · queda 1 día'], $this->labels->situation($lastDay));
    }

    public function testTePasasteEnUnPeriodoCerrado(): void
    {
        $row = $this->row($this->budget(), BudgetOutcome::Exceeded, ['spent' => '1690.40', 'limit' => '1600.00']);
        $this->assertSame(['pill' => '+90,40 €', 'tip' => 'Te pasaste'], $this->labels->situation($row));
    }

    public function testCercaYVasBien(): void
    {
        $near = $this->row($this->budget(), BudgetOutcome::Near, ['spent' => '1328.00', 'limit' => '1600.00', 'elapsed' => 37, 'daysLeft' => 20]);
        $this->assertSame(['pill' => '272 € libres', 'tip' => 'Cerca del límite · 13,60 €/día'], $this->labels->situation($near));

        $withRecurring = $this->row($this->budget(category: null), BudgetOutcome::OnTrack,
            ['spent' => '918.96', 'recurring' => '679.00', 'limit' => '1400.00', 'elapsed' => 37, 'daysLeft' => 20]);
        $this->assertSame(['pill' => '481,04 € libres', 'tip' => 'Vas bien · 24,05 €/día · 679 € son recurrentes'], $this->labels->situation($withRecurring));

        $noDaysLeft = $this->row($this->budget(), BudgetOutcome::OnTrack, ['spent' => '100.00', 'elapsed' => 100]);
        $this->assertSame(['pill' => '400 € libres', 'tip' => 'Vas bien'], $this->labels->situation($noDaysLeft), 'sin días por delante, sin €/día');
    }

    public function testVasRapido(): void
    {
        $month = $this->row($this->budget(), BudgetOutcome::Fast, ['spent' => '300.00', 'elapsed' => 37, 'daysLeft' => 20]);
        $this->assertSame(['pill' => 'Vas rápido', 'tip' => 'Llevas el 60 % y solo ha pasado el 37 % del mes'], $this->labels->situation($month));

        $week = $this->row($this->budget(frequency: Frequency::Weekly), BudgetOutcome::Fast,
            ['period' => self::period('2026-11-11', Frequency::Weekly), 'spent' => '200.00', 'elapsed' => 14, 'daysLeft' => 6]);
        $this->assertSame('Llevas el 40 % y solo ha pasado el 14 % de la semana', $this->labels->situation($week)['tip']);
    }

    public function testMetas(): void
    {
        $income = $this->budget(Budget::TYPE_INCOME, category: null);

        $pending = $this->row($income, BudgetOutcome::GoalPending, ['spent' => '325.00', 'limit' => '1700.00', 'elapsed' => 37, 'daysLeft' => 20]);
        $this->assertSame(['pill' => 'Faltan 1.375 €', 'tip' => 'En camino · quedan 20 días'], $this->labels->situation($pending));

        $over = $this->row($income, BudgetOutcome::GoalReached, ['spent' => '1950.00', 'limit' => '1700.00']);
        $this->assertSame(['pill' => '+250 € sobre la meta', 'tip' => '¡Meta alcanzada!'], $this->labels->situation($over));

        $exact = $this->row($income, BudgetOutcome::GoalReached, ['spent' => '1700.00', 'limit' => '1700.00']);
        $this->assertSame('Meta alcanzada', $this->labels->situation($exact)['pill']);

        $missed = $this->row($income, BudgetOutcome::GoalMissed, ['spent' => '1500.00', 'limit' => '1700.00']);
        $this->assertSame(['pill' => 'Faltaron 200 €', 'tip' => 'No alcanzada'], $this->labels->situation($missed));
    }

    public function testCumplido(): void
    {
        $surplus = $this->row($this->budget(), BudgetOutcome::Met, ['spent' => '480.00']);
        $this->assertSame(['pill' => '20 € de sobra', 'tip' => '¡Cumplido!'], $this->labels->situation($surplus));

        $exact = $this->row($this->budget(), BudgetOutcome::Met, ['spent' => '500.00']);
        $this->assertSame('Justo en el límite', $this->labels->situation($exact)['pill']);
    }

    public function testEnCursoYPorEmpezar(): void
    {
        $quarter = $this->row($this->budget(frequency: Frequency::Quarterly), BudgetOutcome::Running,
            ['period' => self::period('2026-11-11', Frequency::Quarterly), 'spent' => '30.00', 'limit' => '300.00', 'elapsed' => 45]);
        $this->assertSame(['pill' => 'En curso', 'tip' => 'Se evalúa al terminar oct–dic 2026'], $this->labels->situation($quarter));

        $pending = $this->row($this->budget(), BudgetOutcome::Pending, ['period' => self::period('2026-12-01')]);
        $this->assertSame(['pill' => 'Por empezar', 'tip' => 'Aún no ha empezado'], $this->labels->situation($pending));

        $special = $this->row($this->budget(), BudgetOutcome::Pending, ['period' => self::period('2026-12-01'), 'limit' => '150.00', 'usualAmount' => '80.00']);
        $this->assertSame('Importe especial: normalmente 80,00 €', $this->labels->situation($special)['tip']);
    }

    public function testUnaSituacionDeResumenEnUnPeriodoSueltoEsUnError(): void
    {
        $this->expectException(\LogicException::class);
        $this->labels->situation($this->row($this->budget(), BudgetOutcome::AllMet));
    }

    // ── Etiqueta y tooltip de una tira ────────────────────────────────────

    public function testTiraTodoCumplido(): void
    {
        $row = $this->summary($this->budget(frequency: Frequency::Weekly), BudgetOutcome::AllMet, 4, 4);
        $this->assertSame(['pill' => '¡Todos cumplidos!', 'tip' => '¡Todos cumplidos!'], $this->labels->situation($row));
    }

    public function testTiraConUnFallo(): void
    {
        $week = $this->summary($this->budget(frequency: Frequency::Weekly), BudgetOutcome::PartlyMet, 3, 4,
            [self::period('2026-10-19', Frequency::Weekly)]);
        $this->assertSame(['pill' => 'Sem. del 19 oct', 'tip' => 'Te pasaste en la semana del 19 oct 2026'], $this->labels->situation($week));

        $month = $this->summary($this->budget(Budget::TYPE_INCOME), BudgetOutcome::MostlyMet, 9, 10, [self::period('2026-08-01')]);
        $this->assertSame(['pill' => 'Agosto', 'tip' => 'No llegaste en agosto 2026'], $this->labels->situation($month));
    }

    public function testTiraConVariosFallos(): void
    {
        $weekly = $this->budget(frequency: Frequency::Weekly);

        $two = $this->summary($weekly, BudgetOutcome::PartlyMet, 2, 4,
            [self::period('2026-10-05', Frequency::Weekly), self::period('2026-10-19', Frequency::Weekly)]);
        $this->assertSame(['pill' => 'Te pasaste en 2', 'tip' => 'Te pasaste en: sem. del 5 oct y sem. del 19 oct'], $this->labels->situation($two));

        $three = $this->summary($this->budget(Budget::TYPE_INCOME), BudgetOutcome::PartlyMet, 7, 10,
            [self::period('2026-02-01'), self::period('2026-05-01'), self::period('2026-10-01')]);
        $this->assertSame('No llegaste en: febrero, mayo y octubre', $this->labels->situation($three)['tip']);

        $many = $this->summary($weekly, BudgetOutcome::RarelyMet, 3, 10,
            array_map(fn (int $i) => self::period('2026-01-05', Frequency::Weekly)->offset($i), range(0, 6)));
        $this->assertSame(['pill' => 'Te pasaste en 7', 'tip' => 'Te pasaste en 7 de 10 semanas'], $this->labels->situation($many), 'más de 6: solo el número');
    }

    // ── Cifra, barra y segmentos ──────────────────────────────────────────

    public function testCifra(): void
    {
        $open = $this->row($this->budget(), BudgetOutcome::Over, ['spent' => '526.00', 'elapsed' => 37]);
        $this->assertSame(['strong' => '526', 'rest' => '/ 500 € este mes'], $this->labels->amount($open));

        $closed = $this->row($this->budget(), BudgetOutcome::Exceeded, ['period' => self::period('2026-10-01'), 'spent' => '1690.00', 'limit' => '1600.00']);
        $this->assertSame(['strong' => '1.690', 'rest' => '/ 1.600 € en octubre'], $this->labels->amount($closed));

        $future = $this->row($this->budget(frequency: Frequency::Weekly), BudgetOutcome::Pending,
            ['period' => self::period('2026-12-07', Frequency::Weekly), 'limit' => '40.00']);
        $this->assertSame(['strong' => '0', 'rest' => '/ 40 € en la sem. del 7 dic'], $this->labels->amount($future));

        $cents = $this->row($this->budget(), BudgetOutcome::OnTrack, ['spent' => '109.36', 'limit' => '420.00', 'elapsed' => 37]);
        $this->assertSame('109,36', $this->labels->amount($cents)['strong']);

        $strip = $this->summary($this->budget(frequency: Frequency::Weekly), BudgetOutcome::PartlyMet, 3, 4);
        $this->assertSame(['strong' => '3', 'rest' => 'de 4 semanas'], $this->labels->amount($strip));
        $this->assertSame(['strong' => '1', 'rest' => 'de 1 mes'], $this->labels->amount($this->summary($this->budget(), BudgetOutcome::AllMet, 1, 1)), 'en singular');

        // Un periodo con su tira: la cifra es la del periodo, como sin tira.
        $withStrip = $this->row($this->budget(frequency: Frequency::Weekly), BudgetOutcome::Near, [
            'period' => self::period('2026-11-09', Frequency::Weekly), 'spent' => '19.09', 'limit' => '20.00', 'elapsed' => 43,
            'segments' => [self::segment('2026-11-02', 'met'), self::segment('2026-11-09', 'open')],
        ]);
        $this->assertSame(['strong' => '19,09', 'rest' => '/ 20 € esta semana'], $this->labels->amount($withStrip));
    }

    public function testTextoAccesibleDeLaBarra(): void
    {
        $this->assertSame('105 % del límite', $this->labels->barLabel($this->row($this->budget(), BudgetOutcome::Over, ['spent' => '526.00', 'elapsed' => 37])));
        $this->assertSame('19 % del objetivo', $this->labels->barLabel($this->row($this->budget(Budget::TYPE_INCOME), BudgetOutcome::GoalPending, ['spent' => '325.00', 'limit' => '1700.00', 'elapsed' => 37])));
        $this->assertSame('3 de 4 cumplidos', $this->labels->barLabel($this->summary($this->budget(), BudgetOutcome::PartlyMet, 3, 4)));

        // Un periodo con su tira: cuenta los segmentos cerrados; sin ninguno, lo del periodo.
        $weekly = $this->budget(frequency: Frequency::Weekly);
        $args = ['period' => self::period('2026-11-09', Frequency::Weekly), 'spent' => '30.00', 'limit' => '40.00', 'elapsed' => 43];
        $this->assertSame('1 de 2 cumplidos', $this->labels->barLabel($this->row($weekly, BudgetOutcome::Fast, $args + ['segments' => [
            self::segment('2026-10-26', 'failed'), self::segment('2026-11-02', 'met'), self::segment('2026-11-09', 'open'), self::segment('2026-11-16', 'future'),
        ]])));
        $this->assertSame('75 % del límite', $this->labels->barLabel($this->row($weekly, BudgetOutcome::Fast, $args + ['segments' => [
            self::segment('2026-11-02', 'none'), self::segment('2026-11-09', 'open'),
        ]])));
    }

    public function testTooltipDeLosSegmentos(): void
    {
        $expense = $this->summary($this->budget(), BudgetOutcome::PartlyMet, 7, 10);
        $segment = fn (string $date, string $state, string $spent, string $limit = '500.00', Frequency $f = Frequency::Monthly)
            => ['period' => self::period($date, $f), 'state' => $state, 'spent' => $spent, 'limit' => $limit];

        $this->assertSame('Octubre 2026: 1.690 / 1.600 €, +90 €', $this->labels->segmentTip($expense, $segment('2026-10-01', 'failed', '1690.00', '1600.00')));
        $this->assertSame('Septiembre 2026: 480 / 500 €', $this->labels->segmentTip($expense, $segment('2026-09-01', 'met', '480.00')));
        $this->assertSame('Noviembre 2026 (en curso): 400 / 500 €', $this->labels->segmentTip($expense, $segment('2026-11-01', 'open', '400.00')));
        $this->assertSame('Diciembre 2026: por venir', $this->labels->segmentTip($expense, $segment('2026-12-01', 'future', '0.00')));
        $this->assertSame('Enero 2026: sin presupuesto', $this->labels->segmentTip($expense, $segment('2026-01-01', 'none', '0.00', '0.00')));

        $income = $this->summary($this->budget(Budget::TYPE_INCOME, Frequency::Weekly), BudgetOutcome::PartlyMet, 2, 4);
        $this->assertSame('Semana del 5 oct 2026: 0 / 350 €, faltaron 350 €',
            $this->labels->segmentTip($income, $segment('2026-10-05', 'failed', '0.00', '350.00', Frequency::Weekly)));
        $this->assertSame('Semana del 12 oct 2026: 420 / 350 €, +70 €',
            $this->labels->segmentTip($income, $segment('2026-10-12', 'met', '420.00', '350.00', Frequency::Weekly)), 'meta superada: el excedente');
    }

    // ── Cabecera del panel ────────────────────────────────────────────────

    public function testCabeceraDelPanel(): void
    {
        $budget = $this->budget();
        $met = $this->row($budget, BudgetOutcome::Met, ['spent' => '480.00', 'met' => 1, 'closed' => 1]);
        $exceeded = $this->row($budget, BudgetOutcome::Exceeded, ['spent' => '600.00', 'closed' => 1]);
        $running = $this->row($budget, BudgetOutcome::Running, ['spent' => '30.00', 'elapsed' => 45]);

        $this->assertSame(['wide' => 'noviembre 2026 · día 11 de 30', 'narrow' => 'día 11 de 30'],
            $this->labels->panelHint(self::panel('current', false, 'noviembre 2026', [$met])));
        $this->assertSame(['wide' => 'noviembre 2026 · día 30 de 30', 'narrow' => 'día 30 de 30'],
            $this->labels->panelHint(self::panel('current', false, 'noviembre 2026', [$met], today: '2026-11-30')));
        $this->assertSame(['wide' => 'octubre 2026 · mes cerrado · cumpliste 1 de 2', 'narrow' => 'octubre · cumpliste 1 de 2'],
            $this->labels->panelHint(self::panel('past', false, 'octubre 2026', [$exceeded, $met, $running])), 'lo aún en curso no cuenta');
        $this->assertSame(['wide' => 'octubre 2026 · mes cerrado', 'narrow' => 'octubre · mes cerrado'],
            $this->labels->panelHint(self::panel('past', false, 'octubre 2026', [$running])));
        $this->assertSame(['wide' => 'diciembre 2026 · aún no ha empezado', 'narrow' => 'aún no ha empezado'],
            $this->labels->panelHint(self::panel('future', false, 'diciembre 2026', [$met])));

        $year = $this->summary($budget, BudgetOutcome::PartlyMet, 7, 10);
        $this->assertSame(['wide' => '2026 · en curso · 70 % de periodos cumplidos', 'narrow' => '2026 · 70 % cumplidos'],
            $this->labels->panelHint(self::panel('current', true, '2026', [$year])));
        $this->assertSame(['wide' => '2025 · año cerrado · 70 % de periodos cumplidos', 'narrow' => '2025 · 70 % cumplidos'],
            $this->labels->panelHint(self::panel('past', true, '2025', [$year])));
        $this->assertSame(['wide' => '2027 · aún no ha empezado', 'narrow' => '2027 · aún no ha empezado'],
            $this->labels->panelHint(self::panel('future', true, '2027', [$this->row($budget, BudgetOutcome::Pending)])));
    }

    // ── KPI ───────────────────────────────────────────────────────────────

    public function testKpi(): void
    {
        $budget = $this->budget();
        $named = fn (string $name, BudgetOutcome $outcome, array $args = []) => $this->row($this->budget(category: $name), $outcome, $args);

        $this->assertSame(['value' => 'Ninguno', 'unit' => '', 'note' => 'Fija un límite de gasto o una meta →', 'tone' => 'primary'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', [], 0)));
        $this->assertSame(['value' => '—', 'unit' => '', 'note' => 'Ninguno en este periodo', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', [], 2)));

        $this->assertSame(['value' => '70 %', 'unit' => 'de periodos cumplidos', 'note' => '7 de 10', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('current', true, '2026', [$this->summary($budget, BudgetOutcome::PartlyMet, 7, 10)])));
        $this->assertSame(['value' => '—', 'unit' => 'de periodos cumplidos', 'note' => '', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('future', true, '2027', [$this->row($budget, BudgetOutcome::Pending)])));

        $risky = [$named('Ocio', BudgetOutcome::OnTrack), $named('Restaurantes', BudgetOutcome::Near), $named('Alimentación', BudgetOutcome::Over)];
        // Sin la lista de «En riesgo» desde el 09/12/2026 (comentada en kpi()).
        $this->assertSame(['value' => '1 de 3', 'unit' => 'van bien', 'note' => '', 'tone' => 'warning'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', $risky)));
        $this->assertSame(['value' => '1 de 1', 'unit' => 'van bien', 'note' => 'Todo en orden', 'tone' => 'success'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', [$named('Ocio', BudgetOutcome::OnTrack)])));

        // Un semanal que empieza la semana que viene sale en el mes en curso, pero
        // no cuenta en «van bien»; si no ha empezado ninguno, como un mes futuro.
        $upcoming = $named('Restaurantes', BudgetOutcome::Pending);
        $this->assertSame(['value' => '1 de 1', 'unit' => 'van bien', 'note' => 'Todo en orden', 'tone' => 'success'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', [$named('Ocio', BudgetOutcome::OnTrack), $upcoming])));
        $this->assertSame(['value' => '1', 'unit' => 'activo', 'note' => 'Aún no ha empezado', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('current', false, 'noviembre 2026', [$upcoming])));

        $past = [$this->row($budget, BudgetOutcome::Met, ['closed' => 1, 'met' => 1]), $this->row($budget, BudgetOutcome::Exceeded, ['closed' => 1]), $this->row($budget, BudgetOutcome::Running)];
        $this->assertSame(['value' => '1 de 2', 'unit' => 'cumplidos', 'note' => '1 aún en curso', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('past', false, 'octubre 2026', $past)));

        $pending = $this->row($budget, BudgetOutcome::Pending);
        $this->assertSame(['value' => '1', 'unit' => 'activo', 'note' => 'Aún no ha empezado', 'tone' => 'secondary'],
            $this->labels->kpi(self::panel('future', false, 'diciembre 2026', [$pending])));
        $this->assertSame('activos', $this->labels->kpi(self::panel('future', false, 'diciembre 2026', [$pending, $pending]))['unit']);
    }

    // ── Detalle ───────────────────────────────────────────────────────────

    public function testResultadoDeCadaPeriodoEnElDetalle(): void
    {
        $expense = $this->summary($this->budget(), BudgetOutcome::PartlyMet, 1, 2);
        $income = $this->summary($this->budget(Budget::TYPE_INCOME), BudgetOutcome::PartlyMet, 1, 2);
        $segment = fn (string $state, string $spent, ?BudgetOutcome $outcome = null)
            => ['period' => self::period('2026-10-01'), 'state' => $state, 'spent' => $spent, 'limit' => '500.00', 'outcome' => $outcome];

        $this->assertSame(['label' => 'Cumplido', 'tone' => 'success'], $this->labels->periodResult($expense, $segment('met', '480.00')));
        $this->assertSame(['label' => '+90 €', 'tone' => 'danger'], $this->labels->periodResult($expense, $segment('failed', '590.00')));
        $this->assertSame(['label' => 'Vas rápido', 'tone' => 'warning'], $this->labels->periodResult($expense, $segment('open', '300.00', BudgetOutcome::Fast)), 'el en curso: cómo va');

        $this->assertSame(['label' => 'Alcanzada', 'tone' => 'success'], $this->labels->periodResult($income, $segment('met', '500.00')));
        $this->assertSame(['label' => '+70 €', 'tone' => 'success'], $this->labels->periodResult($income, $segment('met', '570.00')), 'meta superada: el excedente');
        $this->assertSame(['label' => 'Faltaron 200 €', 'tone' => 'danger'], $this->labels->periodResult($income, $segment('failed', '300.00')));
        $this->assertSame(['label' => 'Por venir', 'tone' => 'secondary'], $this->labels->periodResult($income, $segment('future', '0.00')));
    }

    public function testCumplidosTrasElResumenDelDetalle(): void
    {
        $this->assertSame('cumplidos', $this->labels->metSuffix($this->summary($this->budget(), BudgetOutcome::PartlyMet, 10, 11)), '10 de 11 meses cumplidos');
        $this->assertSame('cumplido', $this->labels->metSuffix($this->summary($this->budget(), BudgetOutcome::AllMet, 1, 1)), 'en singular');
        $this->assertSame('cumplidas', $this->labels->metSuffix($this->summary($this->budget(frequency: Frequency::Weekly), BudgetOutcome::MostlyMet, 3, 4)), 'semanas: en femenino');
        $this->assertSame('cumplidos', $this->labels->metSuffix($this->summary($this->budget(Budget::TYPE_INCOME, Frequency::Quarterly), BudgetOutcome::PartlyMet, 1, 2)), 'también las metas');
        $this->assertSame('', $this->labels->metSuffix($this->row($this->budget(), BudgetOutcome::OnTrack)), 'un periodo: nada');
    }

    // ── «Al guardar» (modal de edición) ───────────────────────────────────

    /** El `current` de BudgetEditor::preview(), con lo que lee previewCurrent(). */
    private static function current(string $spent, string $limit, BudgetOutcome $outcome, ?BudgetOutcome $before): array
    {
        return ['spent' => $spent, 'limit' => $limit, 'percent' => BudgetRow::percentOf($spent, $limit), 'outcome' => $outcome, 'before' => $before];
    }

    public function testAlGuardarConElPeriodoEnCursoDeUnGasto(): void
    {
        $expense = $this->budget();

        // El mockup: sube de 600 a 1.200 con 950 gastados.
        $this->assertSame(
            ['left' => 'Te quedan 250 €', 'spent' => '950 € gastados', 'shift' => 'Dejas de pasarte', 'bar' => '79 % del límite'],
            $this->labels->previewCurrent($expense, self::current('950.00', '1200.00', BudgetOutcome::Fast, BudgetOutcome::Over)),
        );

        $over = $this->labels->previewCurrent($expense, self::current('696.00', '500.00', BudgetOutcome::Over, BudgetOutcome::OnTrack));
        $this->assertSame(['196 € por encima', 'Te pasas del límite'], [$over['left'], $over['shift']]);
        $this->assertSame('Sigues pasándote', $this->labels->previewCurrent($expense, self::current('696.00', '650.00', BudgetOutcome::Over, BudgetOutcome::Over))['shift']);
        $this->assertSame('Justo en el límite', $this->labels->previewCurrent($expense, self::current('500.00', '500.00', BudgetOutcome::Near, BudgetOutcome::Over))['left']);

        // Sin cruzar el límite, la situación nueva.
        $this->assertSame('Cerca del límite', $this->labels->previewCurrent($expense, self::current('450.00', '500.00', BudgetOutcome::Near, BudgetOutcome::OnTrack))['shift']);
        $this->assertSame('Vas bien', $this->labels->previewCurrent($expense, self::current('100.00', '500.00', BudgetOutcome::OnTrack, BudgetOutcome::OnTrack))['shift']);
        // Un periodo que aún no contaba (las fechas nuevas lo meten): sin comparación.
        $this->assertSame('Te has pasado', $this->labels->previewCurrent($expense, self::current('696.00', '500.00', BudgetOutcome::Over, null))['shift']);
    }

    public function testAlGuardarConElPeriodoEnCursoDeUnaMeta(): void
    {
        $income = $this->budget(Budget::TYPE_INCOME, category: null);

        $this->assertSame(
            ['left' => 'Te faltan 3.175 €', 'spent' => '1.825 € ingresados', 'shift' => 'Dejas de alcanzar la meta', 'bar' => '37 % del objetivo'],
            $this->labels->previewCurrent($income, self::current('1825.00', '5000.00', BudgetOutcome::GoalPending, BudgetOutcome::GoalReached)),
        );
        $reached = $this->labels->previewCurrent($income, self::current('1825.00', '1000.00', BudgetOutcome::GoalReached, BudgetOutcome::GoalPending));
        $this->assertSame(['+825 € sobre la meta', 'Alcanzas la meta'], [$reached['left'], $reached['shift']]);
        $this->assertSame('Justo en la meta', $this->labels->previewCurrent($income, self::current('1000.00', '1000.00', BudgetOutcome::GoalReached, BudgetOutcome::GoalReached))['left']);
        $this->assertSame('En camino', $this->labels->previewCurrent($income, self::current('100.00', '1000.00', BudgetOutcome::GoalPending, BudgetOutcome::GoalPending))['shift']);
    }
}
