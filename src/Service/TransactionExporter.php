<?php

namespace App\Service;

use App\Entity\Transaction;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Hoja de Excel con unos movimientos, en el orden en que llegan: fecha, nombre,
 * descripción, categoría, importe y divisa. Sin el tipo: lo dice el signo del
 * importe (negativo, gasto). La divisa, aunque sea la misma en todas las filas
 * (la de la cuenta), para que cada fila se entienda sola al copiarla o filtrarla.
 *
 * Fechas e importes van como valores de Excel (fecha y número), no como texto,
 * para que se puedan ordenar y sumar. Los textos van siempre como texto
 * explícito: un nombre que empiece por «=» no se convierte en fórmula
 * (inyección de fórmulas).
 */
class TransactionExporter
{
    private const HEADERS = ['Fecha', 'Nombre', 'Descripción', 'Categoría', 'Importe', 'Divisa'];

    /** @param iterable<Transaction> $transactions */
    public function spreadsheet(iterable $transactions, string $currency): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Movimientos');

        $sheet->fromArray(self::HEADERS);
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);

        $row = 1;
        foreach ($transactions as $tx) {
            ++$row;
            $sheet->setCellValue("A$row", Date::PHPToExcel($tx->getDate()));
            $sheet->setCellValueExplicit("B$row", (string) $tx->getName(), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C$row", (string) $tx->getDescription(), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D$row", (string) $tx->getCategory()?->getName(), DataType::TYPE_STRING);
            $sheet->setCellValue("E$row", ($tx->isExpense() ? -1 : 1) * (float) $tx->getAmount());
            $sheet->setCellValueExplicit("F$row", $currency, DataType::TYPE_STRING);
        }

        if ($row > 1) {
            $sheet->getStyle("A2:A$row")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getStyle("E2:E$row")->getNumberFormat()->setFormatCode('#,##0.00;-#,##0.00');
        }
        // Cabecera fija y con filtros, columnas a la medida del contenido.
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:F$row");
        foreach (range('A', 'F') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        return $spreadsheet;
    }
}
