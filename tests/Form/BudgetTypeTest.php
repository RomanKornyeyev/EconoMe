<?php

namespace App\Tests\Form;

use App\Form\BudgetType;
use PHPUnit\Framework\TestCase;

/**
 * Periodos elegibles para empezar y terminar un presupuesto: desde el 1 de enero
 * del año anterior hasta unos pocos periodos después del en curso.
 */
class BudgetTypeTest extends TestCase
{
    /** @return list<string> */
    private static function keys(array $frequency): array
    {
        return array_column($frequency['periods'], 0);
    }

    public function testEnFebreroSePuedeEmpezarDesdeEneroDelAnoAnterior(): void
    {
        $options = BudgetType::periodOptions(new \DateTimeImmutable('2027-02-10'));
        $monthly = $options['frequencies']['monthly'];

        $this->assertSame('2026-01-01', $options['earliest']);
        $this->assertSame('2026-01-01', self::keys($monthly)[0], 'enero de 2026 entra, aunque sean 13 meses');
        $this->assertSame('2027-02-01', $monthly['current']);
        $this->assertSame('2027-04-01', $monthly['lastStart'], 'el en curso y los dos siguientes');
        $this->assertSame('2028-01-01', self::keys($monthly)[array_key_last($monthly['periods'])], 'el fin, hasta 11 después del en curso');
        $this->assertSame(['2026-01-01', 'enero 2026', '2026-01-31'], $monthly['periods'][0]);
    }

    public function testEnDiciembreElMargenLlegaACasiDosAnos(): void
    {
        $options = BudgetType::periodOptions(new \DateTimeImmutable('2026-12-15'));

        $monthly = self::keys($options['frequencies']['monthly']);
        $this->assertSame('2025-01-01', $monthly[0]);
        $this->assertSame(23, array_search('2026-12-01', $monthly, true), '23 meses antes del en curso');

        $quarterly = self::keys($options['frequencies']['quarterly']);
        $this->assertSame('2025-01-01', $quarterly[0]);

        $yearly = $options['frequencies']['yearly'];
        $this->assertSame(['2025-01-01', '2026-01-01'], \array_slice(self::keys($yearly), 0, 2));
        $this->assertSame('2028-01-01', $yearly['lastStart']);

        // Todo se agrupa por año salvo los anuales: cada opción ya es un año.
        $this->assertSame(
            ['weekly' => true, 'monthly' => true, 'quarterly' => true, 'semiannual' => true, 'yearly' => false],
            array_map(fn (array $f) => $f['grouped'], $options['frequencies']),
        );
    }

    public function testLasSemanasSonLasQueEmpiezanDesdeEseDia(): void
    {
        $weekly = BudgetType::periodOptions(new \DateTimeImmutable('2026-11-19'))['frequencies']['weekly'];
        $keys = self::keys($weekly);

        // El 1 de enero de 2025 es miércoles: la semana del 30 dic 2024 es de 2024.
        $this->assertSame('2025-01-06', $keys[0]);
        $this->assertSame('2026-11-16', $weekly['current']);
        $this->assertSame('2026-11-30', $weekly['lastStart']);
        $this->assertSame('2027-02-01', $keys[array_key_last($keys)]);
        $this->assertSame('2025-01-12', $weekly['periods'][0][2], 'último día de la semana');
    }
}
