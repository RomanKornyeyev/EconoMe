<?php

namespace App\Service;

/**
 * Formato de los importes: «1.234,56 €». Una sola fuente para PHP y Twig (los
 * filtros `money`, `money_short` y `amount_short` de App\Twig\MoneyExtension).
 *
 * Acepta lo que llega de Doctrine y bcmath (cadenas «1234.50») y también
 * números. Formatea como el filtro `number_format` de Twig, que es lo que había
 * antes: el valor pasa a float y se redondea a 2 decimales.
 */
final class MoneyFormatter
{
    private const SYMBOLS = ['EUR' => '€', 'USD' => '$', 'GBP' => '£'];

    /** «1.234,56 €»: siempre con céntimos. */
    public function money(string|int|float|null $amount, string $currency): string
    {
        return $this->number($amount) . ' ' . $this->symbol($currency);
    }

    /**
     * «526 €», «109,36 €»: sin «,00» si es redondo y con céntimos si los tiene.
     * Así una cifra compacta nunca contradice a la situación (500,40 de 500 se
     * ve pasado).
     */
    public function moneyShort(string|int|float|null $amount, string $currency): string
    {
        return $this->amountShort($amount) . ' ' . $this->symbol($currency);
    }

    /** La cifra de moneyShort() sin el símbolo: «526», «109,36». */
    public function amountShort(string|int|float|null $amount): string
    {
        $number = $this->number($amount);

        return str_ends_with($number, ',00') ? substr($number, 0, -3) : $number;
    }

    /** «€», «$», «£», o el propio código si no es una de esas. */
    public function symbol(string $currency): string
    {
        return self::SYMBOLS[$currency] ?? $currency;
    }

    /** «1.234,56». */
    private function number(string|int|float|null $amount): string
    {
        return number_format((float) $amount, 2, ',', '.');
    }
}
