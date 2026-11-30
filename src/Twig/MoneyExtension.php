<?php

namespace App\Twig;

use App\Service\MoneyFormatter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Filtros de importes, con el mismo formato que MoneyFormatter en PHP:
 *
 *     {{ row.limit|money(currency) }}         «1.234,56 €»
 *     {{ row.remaining|money_short(currency) }} «526 €», «109,36 €»
 *     {{ row.spent|amount_short }}             «526», «109,36»
 */
class MoneyExtension extends AbstractExtension
{
    public function __construct(
        private MoneyFormatter $formatter,
    ) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('money', $this->formatter->money(...)),
            new TwigFilter('money_short', $this->formatter->moneyShort(...)),
            new TwigFilter('amount_short', $this->formatter->amountShort(...)),
        ];
    }
}
