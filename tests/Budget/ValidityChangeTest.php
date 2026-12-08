<?php

namespace App\Tests\Budget;

use App\Budget\AmountChange;
use App\Budget\AmountSchedule;
use App\Budget\BudgetPeriod;
use App\Budget\ValidityChange;
use App\Enum\Frequency;
use PHPUnit\Framework\TestCase;

/**
 * Qué cambia al mover las fechas de un presupuesto (el resumen «Qué va a
 * pasar» de las fechas): periodos que entran y salen, importe inicial y cambios
 * descartados (claude/presupuestos.md §4.5).
 */
class ValidityChangeTest extends TestCase
{
    private static function month(string $date): BudgetPeriod
    {
        return BudgetPeriod::containing(Frequency::Monthly, new \DateTimeImmutable($date));
    }

    private static function change(AmountSchedule $old, string $first, ?string $last): ?ValidityChange
    {
        return ValidityChange::between($old, $old->withValidity(self::month($first), $last === null ? null : self::month($last)));
    }

    /** @param list<array{label: string}> $ranges */
    private static function labels(array $ranges): array
    {
        return array_map(fn (array $range) => $range['label'], $ranges);
    }

    /** @param list<AmountChange> $changes */
    private static function gone(array $changes): array
    {
        return array_map(fn (AmountChange $change) => $change->from->key() . ' ' . $change->amount, $changes);
    }

    /** 100 € desde ene 2026, 120 € desde feb, 150 € desde mar y 180 € desde jul. */
    private static function escalones(): AmountSchedule
    {
        return new AmountSchedule(self::month('2026-01-01'), null, [
            '2026-01-01' => '100',
            '2026-02-01' => '120',
            '2026-03-01' => '150',
            '2026-07-01' => '180',
        ]);
    }

    public function testSinCambioDeFechasNoHayNada(): void
    {
        $this->assertNull(self::change(self::escalones(), '2026-01-01', null));
    }

    public function testEmpezarAntes(): void
    {
        $change = self::change(self::escalones(), '2025-01-01', null);

        $this->assertTrue($change->startChanged);
        $this->assertFalse($change->endChanged);
        $this->assertSame(['ene–dic 2025'], self::labels($change->added));
        $this->assertSame('100.00', $change->added[0]['amount']);
        $this->assertSame([], $change->removed);
        $this->assertNull($change->initial, 'el importe inicial no cambia');
        $this->assertSame([], $change->discarded);
        $this->assertTrue($change->addsClosed(new \DateTimeImmutable('2026-12-08')));
    }

    public function testEmpezarDespues(): void
    {
        // El ejemplo de la ficha: al empezar en junio, 150 € pasa a ser el inicial.
        $change = self::change(self::escalones(), '2026-06-01', null);

        $this->assertSame([], $change->added);
        $this->assertSame(['ene–may 2026'], self::labels($change->removed));
        $this->assertSame('150.00', $change->initial);
        $this->assertSame(['2026-02-01 120.00'], self::gone($change->discarded), 'el de marzo no se pierde: es el inicial');
    }

    public function testEmpezarDespuesConElMismoImporteNoAnunciaInicial(): void
    {
        $old = new AmountSchedule(self::month('2026-01-01'), null, ['2026-01-01' => '80', '2026-06-01' => '150', '2026-07-01' => '80']);
        $change = self::change($old, '2026-09-01', null);
        $this->assertNull($change->initial);
        $this->assertSame(['2026-06-01 150.00'], self::gone($change->discarded), 'un puntual anterior al inicio se pierde');
    }

    public function testTerminarAntes(): void
    {
        $change = self::change(self::escalones(), '2026-01-01', '2026-05-01');

        $this->assertFalse($change->startChanged);
        $this->assertTrue($change->endChanged);
        $this->assertSame([], $change->added);
        $this->assertSame(['desde jun 2026'], self::labels($change->removed));
        $this->assertSame(['2026-07-01 180.00'], self::gone($change->discarded));
    }

    public function testQuitarElFinYAlargarlo(): void
    {
        $old = AmountSchedule::initial(self::month('2026-06-01'), self::month('2026-07-01'), '50');

        $open = self::change($old, '2026-06-01', null);
        $this->assertSame(['desde ago 2026'], self::labels($open->added));
        $this->assertSame('50.00', $open->added[0]['amount']);
        $this->assertTrue($open->addsClosed(new \DateTimeImmutable('2026-12-08')), 'el parón pasa a contar');
        $this->assertFalse($open->addsClosed(new \DateTimeImmutable('2026-07-15')));

        $longer = self::change($old, '2026-06-01', '2026-08-01');
        $this->assertSame(['ago 2026'], self::labels($longer->added));
        $this->assertSame([], $longer->removed);
    }

    public function testMoverLaVigenciaEnteraYCambiarAmbasPuntas(): void
    {
        $old = AmountSchedule::initial(self::month('2026-01-01'), self::month('2026-03-01'), '50');

        $moved = self::change($old, '2026-07-01', '2026-09-01');
        $this->assertSame(['jul–sep 2026'], self::labels($moved->added));
        $this->assertSame(['ene–mar 2026'], self::labels($moved->removed));

        $wider = self::change($old, '2025-11-01', '2026-05-01');
        $this->assertSame(['nov–dic 2025', 'abr–may 2026'], self::labels($wider->added));
        $this->assertSame([], $wider->removed);
    }
}
