<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Service\TransactionExporter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\TestCase;

/** La hoja del Excel de movimientos: columnas, tipos de celda, signo del importe y divisa. */
class TransactionExporterTest extends TestCase
{
    private function transaction(string $date, string $name, string $type, string $amount, ?string $category = null, ?string $description = null): Transaction
    {
        $account = $this->createStub(Account::class);
        $tx = (new Transaction($account, $this->createStub(User::class)))
            ->setDate(new \DateTime($date))
            ->setName($name)
            ->setType($type)
            ->setAmount($amount)
            ->setDescription($description);
        if ($category !== null) {
            $tx->setCategory((new Category($account))->setName($category));
        }

        return $tx;
    }

    public function testColumnasYFilas(): void
    {
        $sheet = (new TransactionExporter())->spreadsheet([
            $this->transaction('2026-12-10', 'Papelería', Transaction::TYPE_EXPENSE, '45.50', 'Educación', 'Cuadernos'),
            $this->transaction('2026-12-03', 'Nómina', Transaction::TYPE_INCOME, '1300.00'),
        ], 'EUR')->getActiveSheet();

        $this->assertSame(['Fecha', 'Nombre', 'Descripción', 'Categoría', 'Importe', 'Divisa'], $sheet->rangeToArray('A1:F1')[0]);
        $this->assertSame('2026-12-10', Date::excelToDateTimeObject($sheet->getCell('A2')->getValue())->format('Y-m-d'), 'la fecha, como fecha de Excel');
        $this->assertSame(['Papelería', 'Cuadernos', 'Educación'], [$sheet->getCell('B2')->getValue(), $sheet->getCell('C2')->getValue(), $sheet->getCell('D2')->getValue()]);
        $this->assertSame([-45.5, 'EUR'], [$sheet->getCell('E2')->getValue(), $sheet->getCell('F2')->getValue()], 'el gasto, en negativo y como número; la divisa en cada fila');
        $this->assertSame(['', '', 1300.0, 'EUR'], [$sheet->getCell('C3')->getValue(), $sheet->getCell('D3')->getValue(), $sheet->getCell('E3')->getValue(), $sheet->getCell('F3')->getValue()], 'el ingreso, en positivo; sin descripción ni categoría');
        $this->assertSame('A1:F3', $sheet->getAutoFilter()->getRange());
    }

    public function testUnNombreQueEmpiezaPorIgualNoEsUnaFormula(): void
    {
        $sheet = (new TransactionExporter())->spreadsheet([
            $this->transaction('2026-12-10', '=HYPERLINK("http://example.com")', Transaction::TYPE_EXPENSE, '1.00'),
        ], 'EUR')->getActiveSheet();

        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
    }

    public function testSinMovimientosSoloLaCabecera(): void
    {
        $sheet = (new TransactionExporter())->spreadsheet([], 'EUR')->getActiveSheet();

        $this->assertSame(1, $sheet->getHighestRow());
    }
}
