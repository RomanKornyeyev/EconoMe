<?php

namespace App\Tests\Budget;

use App\Budget\AmountSchedule;
use App\Budget\BudgetOutcome;
use App\Budget\BudgetPeriod;
use App\Budget\BudgetRow;
use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\User;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

/**
 * Lo que BudgetRow prepara para el detalle (budget/_detail.html.twig): los
 * periodos de la pestaña «Periodos», las llaves de los tramos de importe bajo
 * la tira y las fechas de la pestaña «Movimientos».
 */
class BudgetRowTest extends TestCase
{
    private function budget(): Budget
    {
        $first = self::month('2026-01-01');

        return new Budget($this->createStub(Account::class), $this->createStub(User::class), Budget::TYPE_EXPENSE, Frequency::Monthly, null, new AmountSchedule($first, null, [$first->key() => '500']));
    }

    private static function month(string $date): BudgetPeriod
    {
        return BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable($date));
    }

    /** Segmento mensual de una tira; los huecos, sin importes (como los deja BudgetEvaluator). */
    private static function segment(string $month, string $state, string $limit = '0.00', string $spent = '0.00', ?BudgetOutcome $outcome = null): array
    {
        return ['period' => self::month($month), 'state' => $state, 'spent' => $spent, 'limit' => $limit, 'outcome' => $outcome, 'fill' => null, 'mark' => null];
    }

    /** Fila resumen con su tira, de enero a diciembre si no se dice otra cosa. */
    private function strip(array $segments): BudgetRow
    {
        return new BudgetRow(budget: $this->budget(), outcome: BudgetOutcome::PartlyMet, from: self::month('2026-02-01'), to: self::month('2026-04-01'), summary: true, met: 1, closed: 2, segments: $segments);
    }

    // ── Pestaña «Periodos» ────────────────────────────────────────────────

    public function testPeriodosEmpezadosDelMasRecienteAlMasAntiguo(): void
    {
        $row = $this->strip([
            self::segment('2026-01-01', BudgetRow::SEGMENT_NONE),
            self::segment('2026-02-01', BudgetRow::SEGMENT_MET, '500.00', '480.00'),
            self::segment('2026-03-01', BudgetRow::SEGMENT_FAILED, '500.00', '590.00'),
            self::segment('2026-04-01', BudgetRow::SEGMENT_OPEN, '500.00', '120.00', BudgetOutcome::OnTrack),
            self::segment('2026-05-01', BudgetRow::SEGMENT_FUTURE, '500.00'),
        ]);

        $periods = $row->startedPeriods();
        $this->assertSame(['2026-04-01', '2026-03-01', '2026-02-01'], array_map(fn (array $s) => $s['period']->key(), $periods), 'sin huecos ni futuros, el en curso arriba');
        $this->assertSame([BudgetRow::SEGMENT_OPEN, BudgetRow::SEGMENT_FAILED, BudgetRow::SEGMENT_MET], array_column($periods, 'state'));
        $this->assertSame(BudgetOutcome::OnTrack, $periods[0]['outcome']);
    }

    public function testSinTiraElPeriodoDeLaFilaSiYaEmpezo(): void
    {
        $budget = $this->budget();
        $october = self::month('2026-10-01');
        $november = self::month('2026-11-01');
        $december = self::month('2026-12-01');

        $met = new BudgetRow(budget: $budget, outcome: BudgetOutcome::Met, from: $october, to: $october, limit: '500.00', spent: '480.00', met: 1, closed: 1);
        $this->assertSame([['period' => $october, 'state' => BudgetRow::SEGMENT_MET, 'spent' => '480.00', 'limit' => '500.00', 'outcome' => null]], $met->startedPeriods());

        $failed = new BudgetRow(budget: $budget, outcome: BudgetOutcome::Exceeded, from: $october, to: $october, limit: '500.00', spent: '590.00', met: 0, closed: 1);
        $this->assertSame(BudgetRow::SEGMENT_FAILED, $failed->startedPeriods()[0]['state']);

        $open = new BudgetRow(budget: $budget, outcome: BudgetOutcome::Fast, from: $november, to: $november, limit: '500.00', spent: '300.00', elapsed: 37);
        $this->assertSame(BudgetRow::SEGMENT_OPEN, $open->startedPeriods()[0]['state']);
        $this->assertSame(BudgetOutcome::Fast, $open->startedPeriods()[0]['outcome'], 'el en curso, con cómo va');

        $future = new BudgetRow(budget: $budget, outcome: BudgetOutcome::Pending, from: $december, to: $december, limit: '500.00');
        $this->assertSame([], $future->startedPeriods(), 'uno por venir no ha empezado');
    }

    // ── Llaves de los tramos de importe ───────────────────────────────────

    public function testTramosDeImporteDeLaTira(): void
    {
        $row = $this->strip([
            self::segment('2026-01-01', BudgetRow::SEGMENT_NONE),
            self::segment('2026-02-01', BudgetRow::SEGMENT_MET, '500.00'),
            self::segment('2026-03-01', BudgetRow::SEGMENT_FAILED, '500'),
            self::segment('2026-04-01', BudgetRow::SEGMENT_OPEN, '550.00'),
            self::segment('2026-05-01', BudgetRow::SEGMENT_FUTURE, '550.00'),
            self::segment('2026-06-01', BudgetRow::SEGMENT_FUTURE, '700.00'),
            self::segment('2026-07-01', BudgetRow::SEGMENT_FUTURE, '550.00'),
            self::segment('2026-08-01', BudgetRow::SEGMENT_NONE),
        ]);

        $this->assertSame([
            ['first' => 1, 'span' => 2, 'limit' => '500.00', 'current' => false],
            ['first' => 3, 'span' => 2, 'limit' => '550.00', 'current' => true],
            ['first' => 5, 'span' => 1, 'limit' => '700.00', 'current' => false],
            ['first' => 6, 'span' => 1, 'limit' => '550.00', 'current' => false],
        ], $row->amountSpans(), 'el mismo importe con céntimos o sin ellos es un tramo; el puntual de junio, uno aparte; en negrita el del en curso');
    }

    public function testUnHuecoCortaElTramo(): void
    {
        $row = $this->strip([
            self::segment('2026-01-01', BudgetRow::SEGMENT_MET, '500.00'),
            self::segment('2026-02-01', BudgetRow::SEGMENT_NONE),
            self::segment('2026-03-01', BudgetRow::SEGMENT_MET, '500.00'),
        ]);

        $this->assertSame([0, 2], array_column($row->amountSpans(), 'first'));
        $this->assertSame([1, 1], array_column($row->amountSpans(), 'span'));
    }

    public function testSinTiraNoHayTramos(): void
    {
        $october = self::month('2026-10-01');
        $row = new BudgetRow(budget: $this->budget(), outcome: BudgetOutcome::Met, from: $october, to: $october, limit: '500.00');

        $this->assertSame([], $row->amountSpans());
    }

    // ── Fechas de la pestaña «Movimientos» ────────────────────────────────

    public function testFechasDeLosMovimientos(): void
    {
        $strip = $this->strip([
            self::segment('2026-01-01', BudgetRow::SEGMENT_NONE),
            self::segment('2026-02-01', BudgetRow::SEGMENT_MET, '500.00'),
            self::segment('2026-03-01', BudgetRow::SEGMENT_OPEN, '500.00'),
            self::segment('2026-04-01', BudgetRow::SEGMENT_FUTURE, '500.00'),
            self::segment('2026-05-01', BudgetRow::SEGMENT_NONE),
        ]);
        [$first, $last] = $strip->validityInView();
        $this->assertSame(['2026-02-01', '2026-04-01'], [$first->key(), $last->key()], 'con tira, de su primer a su último periodo vigente, también los por venir');

        // Una fila de un periodo con su tira (el semanal del mes en curso habla
        // de esta semana): los movimientos son los de toda la tira.
        $live = new BudgetRow(budget: $this->budget(), outcome: BudgetOutcome::OnTrack, from: self::month('2026-03-01'), to: self::month('2026-03-01'), limit: '500.00', elapsed: 40, segments: $strip->segments);
        $this->assertSame(['2026-02-01', '2026-04-01'], array_map(fn (BudgetPeriod $p) => $p->key(), $live->validityInView()));

        $october = self::month('2026-10-01');
        $single = new BudgetRow(budget: $this->budget(), outcome: BudgetOutcome::Met, from: $october, to: $october, limit: '500.00');
        $this->assertSame([$october, $october], $single->validityInView(), 'sin tira, el periodo de la fila');
    }

    // ── Marca del límite de antes («Al guardar» del modal de edición) ─────

    public function testMarcaDelLimiteDeAntes(): void
    {
        // Sube de 600 a 1.200 con 950 llevados: la escala es el límite nuevo.
        $this->assertSame(50.0, BudgetRow::wasMarkOf('950.00', '1200.00', '600.00'));
        // Baja de 600 a 400 con 700 llevados (se pasa): la escala es lo llevado.
        $this->assertSame(85.7, BudgetRow::wasMarkOf('700.00', '400.00', '600.00'));
        $this->assertNull(BudgetRow::wasMarkOf('500.00', '400.00', '600.00'), 'el de antes queda más allá de lo llevado: fuera de la barra');
        $this->assertNull(BudgetRow::wasMarkOf('300.00', '400.00', '600.00'), 'al bajar sin pasarse, el de antes queda fuera');
        $this->assertNull(BudgetRow::wasMarkOf('300.00', '600.00', '600.00'), 'mismo límite: sin marca');
        $this->assertNull(BudgetRow::wasMarkOf('300.00', '600.00', null), 'sin límite de antes (el periodo no contaba)');
    }
}
