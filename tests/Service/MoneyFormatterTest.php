<?php

namespace App\Tests\Service;

use App\Service\MoneyFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Formato de importes: el mismo que daba `number_format(2, ',', '.')` en Twig,
 * y la versión compacta sin «,00».
 */
class MoneyFormatterTest extends TestCase
{
    /** @return iterable<string, array{string|int|float|null, string, string, string}> */
    public static function amounts(): iterable
    {
        //                                importe     money()        moneyShort()   amountShort()
        yield 'redondo'               => ['526.00',   '526,00 €',    '526 €',       '526'];
        yield 'con céntimos'          => ['109.36',   '109,36 €',    '109,36 €',    '109,36'];
        yield 'miles'                 => ['1328',     '1.328,00 €',  '1.328 €',     '1.328'];
        yield 'céntimos no redondea'  => ['500.40',   '500,40 €',    '500,40 €',    '500,40'];
        yield 'negativo'              => ['-11.20',   '-11,20 €',    '-11,20 €',    '-11,20'];
        yield 'cero'                  => ['0',        '0,00 €',      '0 €',         '0'];
        yield 'nulo'                  => [null,       '0,00 €',      '0 €',         '0'];
        yield 'número'                => [1234.5,     '1.234,50 €',  '1.234,50 €',  '1.234,50'];
    }

    #[DataProvider('amounts')]
    public function testFormatos(string|int|float|null $amount, string $money, string $short, string $compact): void
    {
        $formatter = new MoneyFormatter();

        $this->assertSame($money, $formatter->money($amount, 'EUR'));
        $this->assertSame($short, $formatter->moneyShort($amount, 'EUR'));
        $this->assertSame($compact, $formatter->amountShort($amount));
    }

    public function testSimbolos(): void
    {
        $formatter = new MoneyFormatter();

        $this->assertSame('€', $formatter->symbol('EUR'));
        $this->assertSame('$', $formatter->symbol('USD'));
        $this->assertSame('£', $formatter->symbol('GBP'));
        $this->assertSame('CHF', $formatter->symbol('CHF'), 'una moneda sin símbolo, con su código');
        $this->assertSame('12,50 $', $formatter->money('12.5', 'USD'));
    }
}
