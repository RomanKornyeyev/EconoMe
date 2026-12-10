<?php

namespace App\Budget;

use App\Entity\Budget;
use App\Enum\Frequency;
use App\Service\MoneyFormatter;

/**
 * Los textos de cómo va un presupuesto, en un solo sitio: lo que se lee en el
 * panel y el KPI del dashboard, en la página Presupuestos y en «Al guardar» del
 * modal de edición (claude/presupuestos.md §5.3).
 *
 * Solo pone en palabras lo que ya calculó BudgetEvaluator (la situación,
 * BudgetOutcome, y las cifras): no decide nada. Devuelve **texto plano**, nunca
 * HTML; Twig lo escapa y pone el formato (la cifra en negrita, el color de la
 * situación…). Los títulos de cada situación siguen en BudgetOutcome::title().
 *
 * Los `match` sobre BudgetOutcome no tienen `default`: una situación nueva da
 * error hasta que tenga aquí su texto, y los tests lo cazan.
 *
 * En Twig es el global `budget_labels` (config/packages/twig.yaml):
 *
 *     {% set situation = budget_labels.situation(row) %}
 *     {{ situation.pill }} · {{ situation.tip }}
 *
 * Quedan fuera los textos de la configuración y de las acciones (vigencia,
 * próximos cambios de importe, avisos de solapamiento, confirmaciones y
 * mensajes flash): no dependen de cómo va el presupuesto.
 */
final class BudgetLabels
{
    public function __construct(
        private MoneyFormatter $money,
    ) {}

    // ── Panel del dashboard ───────────────────────────────────────────────

    /**
     * Pista de la cabecera del panel: el periodo, si está en curso, cerrado o
     * por empezar, y cuánto se ha cumplido. En móvil, más corta.
     *
     *   Mes en curso  «noviembre 2026 · día 11 de 30» / «día 11 de 30»
     *   Mes cerrado   «octubre 2026 · mes cerrado · cumpliste 3 de 5» / «octubre · cumpliste 3 de 5»
     *   Mes futuro    «diciembre 2026 · aún no ha empezado» / «aún no ha empezado»
     *   Año           «2026 · en curso · 75 % de periodos cumplidos» / «2026 · 75 % cumplidos»
     *
     * @return array{wide: string, narrow: string}
     */
    public function panelHint(BudgetPanel $panel): array
    {
        if ($panel->yearView) {
            $state = match ($panel->tense) {
                'past'   => 'año cerrado',
                'future' => 'aún no ha empezado',
                default  => 'en curso',
            };
            $percent = $panel->periodsPercent();

            return [
                'wide'   => $panel->label . ' · ' . $state . ($percent !== null ? ' · ' . $percent . ' % de periodos cumplidos' : ''),
                'narrow' => $panel->label . ' · ' . ($percent !== null ? $percent . ' % cumplidos' : $state),
            ];
        }

        if ($panel->tense === 'current') {
            $day = 'día ' . $panel->today->format('j') . ' de ' . $panel->today->format('t');

            return ['wide' => $panel->label . ' · ' . $day, 'narrow' => $day];
        }

        if ($panel->tense === 'past') {
            $evaluated = \count($panel->evaluated());
            $verdict = $evaluated > 0 ? 'cumpliste ' . $panel->successCount() . ' de ' . $evaluated : null;
            $month = explode(' ', $panel->label)[0];

            return [
                'wide'   => $panel->label . ' · mes cerrado' . ($verdict !== null ? ' · ' . $verdict : ''),
                'narrow' => $month . ' · ' . ($verdict ?? 'mes cerrado'),
            ];
        }

        return ['wide' => $panel->label . ' · aún no ha empezado', 'narrow' => 'aún no ha empezado'];
    }

    /**
     * La situación de una fila (cómo va): su etiqueta corta («+26 €», «272 €
     * libres», «Sem. del 19 oct», «Te pasaste en 6») y su tooltip con el detalle
     * («Te has pasado · quedan 20 días»). Es la columna «Situación» de la tabla
     * de presupuestos.
     *
     * @return array{pill: string, tip: string}
     */
    public function situation(BudgetRow $row): array
    {
        return $row->summary ? $this->summarySituation($row) : $this->singleSituation($row);
    }

    /**
     * La cifra de una fila, en dos partes: la que va destacada y el resto.
     * «**526** / 500 € este mes», «**1.690** / 1.600 € en octubre», «**3** de
     * 4 semanas».
     *
     * @return array{strong: string, rest: string}
     */
    public function amount(BudgetRow $row): array
    {
        $budget = $row->budget;
        if ($row->summary) {
            $frequency = $budget->getFrequency();

            return ['strong' => (string) $row->met, 'rest' => 'de ' . $row->closed . ' ' . ($row->closed === 1 ? $frequency->unit() : $frequency->unitPlural())];
        }

        $when = $row->isOpen() ? $budget->getFrequency()->current() : $row->period()->inLabel();

        return [
            'strong' => $this->money->amountShort($row->spent),
            'rest'   => '/ ' . $this->money->moneyShort($row->limit, $this->currency($budget)) . ' ' . $when,
        ];
    }

    /**
     * Lo que sigue a la cifra de un resumen donde cabe, en el detalle: «10 de 11
     * meses **cumplidos**», «3 de 4 semanas **cumplidas**». Vacío si la fila no
     * es un resumen.
     */
    public function metSuffix(BudgetRow $row): string
    {
        if (!$row->summary) {
            return '';
        }
        $word = $row->budget->getFrequency() === Frequency::Weekly ? 'cumplida' : 'cumplido';

        return $row->closed === 1 ? $word : $word . 's';
    }

    /**
     * Texto accesible de la barra o la tira: «105 % del límite», «3 de 4
     * cumplidos». La tira de un periodo cuenta sus segmentos cerrados, si hay
     * alguno; si no, lo del periodo.
     */
    public function barLabel(BudgetRow $row): string
    {
        if ($row->summary) {
            return $row->met . ' de ' . $row->closed . ' cumplidos';
        }

        $states = array_column($row->segments, 'state');
        $met = \count(array_keys($states, BudgetRow::SEGMENT_MET, true));
        $closed = $met + \count(array_keys($states, BudgetRow::SEGMENT_FAILED, true));
        if ($closed > 0) {
            return $met . ' de ' . $closed . ' cumplidos';
        }

        return $row->percent() . ' % del ' . ($row->budget->isExpense() ? 'límite' : 'objetivo');
    }

    /**
     * Tooltip de un segmento de la tira: «Octubre 2026: 1.690 / 1.600 €, +90
     * €», «Semana del 5 oct 2026: 0 / 350 €, faltaron 350 €», «Diciembre 2026:
     * por venir», «Enero 2026: sin presupuesto».
     *
     * @param array{period: BudgetPeriod, state: string, spent: string, limit: string} $segment
     */
    public function segmentTip(BudgetRow $row, array $segment): string
    {
        $label = self::capitalize($segment['period']->label());
        if ($segment['state'] === BudgetRow::SEGMENT_NONE) {
            return $label . ': sin presupuesto';
        }
        if ($segment['state'] === BudgetRow::SEGMENT_FUTURE) {
            return $label . ': por venir';
        }

        $currency = $this->currency($row->budget);
        $diff = bcsub($segment['spent'], $segment['limit'], 2);
        $tail = match (true) {
            bccomp($diff, '0', 2) > 0 => ', +' . $this->money->moneyShort($diff, $currency),
            !$row->budget->isExpense() && $segment['state'] === BudgetRow::SEGMENT_FAILED
                => ', faltaron ' . $this->money->moneyShort(bcsub($segment['limit'], $segment['spent'], 2), $currency),
            default => '',
        };

        return $label . ($segment['state'] === BudgetRow::SEGMENT_OPEN ? ' (en curso)' : '') . ': '
            . $this->money->amountShort($segment['spent']) . ' / ' . $this->money->moneyShort($segment['limit'], $currency)
            . $tail;
    }

    /**
     * Resultado de un periodo, para la pestaña «Periodos» del detalle
     * (budget/_detail.html.twig, BudgetRow::startedPeriods()): «Cumplido»,
     * «+90 €», «Faltaron 200 €» o, el en curso, cómo va («Vas rápido»). Con su
     * tono de Bootstrap.
     *
     * @param array{period: BudgetPeriod, state: string, spent: string, limit: string, outcome: ?BudgetOutcome} $segment
     * @return array{label: string, tone: string}
     */
    public function periodResult(BudgetRow $row, array $segment): array
    {
        $currency = $this->currency($row->budget);
        $diff = bcsub($segment['spent'], $segment['limit'], 2);

        return match ($segment['state']) {
            BudgetRow::SEGMENT_MET => [
                'label' => !$row->budget->isExpense() && bccomp($diff, '0', 2) > 0
                    ? '+' . $this->money->moneyShort($diff, $currency)
                    : ($row->budget->isExpense() ? 'Cumplido' : 'Alcanzada'),
                'tone'  => 'success',
            ],
            BudgetRow::SEGMENT_FAILED => [
                'label' => $row->budget->isExpense()
                    ? '+' . $this->money->moneyShort($diff, $currency)
                    : 'Faltaron ' . $this->money->moneyShort(bcsub($segment['limit'], $segment['spent'], 2), $currency),
                'tone'  => 'danger',
            ],
            BudgetRow::SEGMENT_OPEN => $segment['outcome'] !== null
                ? ['label' => $segment['outcome']->title(), 'tone' => $segment['outcome']->tone()]
                : ['label' => 'En curso', 'tone' => 'secondary'],
            BudgetRow::SEGMENT_FUTURE => ['label' => 'Por venir', 'tone' => 'secondary'],
            default                   => ['label' => 'Sin presupuesto', 'tone' => 'secondary'],
        };
    }

    // ── KPI del dashboard ─────────────────────────────────────────────────

    /**
     * La tarjeta «Presupuestos» de los KPIs: la cifra grande, lo que la
     * acompaña y una nota debajo, con su tono (primary, secondary, success o
     * warning). unit y note pueden ir vacías. Desde el 10/12/2026 la tarjeta
     * no pinta la nota (comentada en components/_stats_cards.html.twig): con
     * tono success pone un check verde y deja la nota para lectores de
     * pantalla.
     *
     * @return array{value: string, unit: string, note: string, tone: string}
     */
    public function kpi(BudgetPanel $panel): array
    {
        if ($panel->budgetCount === 0) {
            return ['value' => 'Ninguno', 'unit' => '', 'note' => 'Fija un límite de gasto o una meta →', 'tone' => 'primary'];
        }
        if ($panel->isEmpty()) {
            return ['value' => '—', 'unit' => '', 'note' => 'Ninguno en este periodo', 'tone' => 'secondary'];
        }

        if ($panel->yearView) {
            $percent = $panel->periodsPercent();

            return [
                'value' => $percent === null ? '—' : $percent . ' %',
                // «84 % cumplidos» desde el 10/12/2026, como la cabecera corta
                // del panel: «de periodos cumplidos» partía la línea en lg, y
                // la tarjeta va en una sola.
                'unit'  => 'cumplidos',
                // 'unit'  => 'de periodos cumplidos',
                'note'  => $panel->periodsClosed() > 0 ? $panel->periodsMet() . ' de ' . $panel->periodsClosed() : '',
                'tone'  => 'secondary',
            ];
        }

        // En el mes en curso, «van bien» se cuenta sobre los que ya han empezado:
        // un semanal que empieza la semana que viene sale en el panel, pero aún
        // no va ni bien ni mal. Si no ha empezado ninguno, como un mes futuro.
        $count = \count($panel->rows);
        $started = $panel->startedCount();

        return match (true) {
            $panel->tense === 'current' && $started > 0 => [
                'value' => $panel->goodCount() . ' de ' . $started,
                'unit'  => 'van bien',
                // Sin la lista de «En riesgo» desde el 09/12/2026 (ya la dice el
                // panel, por urgencia); se deja por si vuelve.
                'note'  => $panel->atRisk() === []
                    ? 'Todo en orden'
                    : '',
                    // : 'En riesgo: ' . implode(', ', array_map(fn (BudgetRow $row) => $row->budget->getName(), $panel->atRisk())),
                'tone'  => $panel->atRisk() === [] ? 'success' : 'warning',
            ],
            $panel->tense === 'past' => [
                'value' => $panel->successCount() . ' de ' . \count($panel->evaluated()),
                'unit'  => 'cumplidos',
                'note'  => $panel->runningCount() > 0 ? $panel->runningCount() . ' aún en curso' : '',
                'tone'  => 'secondary',
            ],
            default => [
                'value' => (string) $count,
                'unit'  => $count === 1 ? 'activo' : 'activos',
                'note'  => 'Aún no ha empezado',
                'tone'  => 'secondary',
            ],
        };
    }

    // ── «Al guardar» (modal de edición) ───────────────────────────────────

    /**
     * Cómo queda el periodo en curso con el importe nuevo, en «Al guardar»:
     *
     *   - left: lo que queda, a la derecha de su nombre y con el tono de la
     *     situación: «Te quedan 250 €», «Justo en el límite», «150 € por
     *     encima»; en una meta, «Te faltan 300 €», «Justo en la meta», «+50 €
     *     sobre la meta».
     *   - spent: bajo la barra, «950 € gastados», «1.825 € ingresados».
     *   - shift: a su lado, qué cambia respecto a ahora si cruza el límite (o
     *     la meta): «Dejas de pasarte», «Te pasas del límite», «Sigues
     *     pasándote», «Alcanzas la meta», «Dejas de alcanzar la meta». Si no lo
     *     cruza, o si el periodo aún no contaba, la situación nueva: «Vas bien»,
     *     «Vas rápido», «En camino»…
     *   - bar: texto accesible de la barra, «79 % del límite».
     *
     * @param array{spent: string, limit: string, percent: int, outcome: BudgetOutcome, before: ?BudgetOutcome} $current
     *        el `current` de BudgetEditor::preview(); `before`, la situación
     *        con el límite de ahora (null si el periodo no contaba)
     * @return array{left: string, spent: string, shift: string, bar: string}
     */
    public function previewCurrent(Budget $budget, array $current): array
    {
        $currency = $this->currency($budget);
        $expense = $budget->isExpense();
        $diff = bcsub($current['limit'], $current['spent'], 2);
        $sign = bccomp($diff, '0', 2);
        $gap = $this->money->moneyShort(ltrim($diff, '-'), $currency);
        $before = $current['before'];
        $after = $current['outcome'];

        $left = match (true) {
            $sign > 0  => ($expense ? 'Te quedan ' : 'Te faltan ') . $gap,
            $sign == 0 => $expense ? 'Justo en el límite' : 'Justo en la meta',
            default    => $expense ? $gap . ' por encima' : '+' . $gap . ' sobre la meta',
        };

        $shift = match (true) {
            $before === BudgetOutcome::Over && $after === BudgetOutcome::Over => 'Sigues pasándote',
            $before === BudgetOutcome::Over                                   => 'Dejas de pasarte',
            $before !== null && $after === BudgetOutcome::Over                => 'Te pasas del límite',
            $before === BudgetOutcome::GoalPending && $after === BudgetOutcome::GoalReached => 'Alcanzas la meta',
            $before === BudgetOutcome::GoalReached && $after === BudgetOutcome::GoalPending => 'Dejas de alcanzar la meta',
            default => $after->title(),
        };

        return [
            'left'  => $left,
            'spent' => $this->money->moneyShort($current['spent'], $currency) . ($expense ? ' gastados' : ' ingresados'),
            'shift' => $shift,
            'bar'   => $current['percent'] . ' % del ' . ($expense ? 'límite' : 'objetivo'),
        ];
    }

    // ── Interno ───────────────────────────────────────────────────────────

    /** @return array{pill: string, tip: string} */
    private function singleSituation(BudgetRow $row): array
    {
        $outcome = $row->outcome;
        $budget = $row->budget;
        $currency = $this->currency($budget);
        $title = $outcome->title();
        $excess = bcsub($row->spent, $row->limit ?? '0', 2);
        $daysLeft = match (true) {
            $row->daysLeft <= 0  => '',
            $row->daysLeft === 1 => ' · queda 1 día',
            default              => ' · quedan ' . $row->daysLeft . ' días',
        };

        return match ($outcome) {
            BudgetOutcome::Over, BudgetOutcome::Exceeded => [
                'pill' => '+' . $this->money->moneyShort($excess, $currency),
                'tip'  => $title . $daysLeft,
            ],
            BudgetOutcome::OnTrack, BudgetOutcome::Near => [
                'pill' => $this->money->moneyShort($row->remaining(), $currency) . ' libres',
                'tip'  => $title
                    . ($row->perDay() !== null ? ' · ' . $this->money->money($row->perDay(), $currency) . '/día' : '')
                    . (bccomp($row->recurring, '0', 2) > 0 ? ' · ' . $this->money->moneyShort($row->recurring, $currency) . ' son recurrentes' : ''),
            ],
            BudgetOutcome::Fast => [
                'pill' => $title,
                'tip'  => 'Llevas el ' . $row->percent() . ' % y solo ha pasado el ' . $row->elapsed . ' % ' . $budget->getFrequency()->ofUnit(),
            ],
            BudgetOutcome::GoalPending => [
                'pill' => 'Faltan ' . $this->money->moneyShort($row->remaining(), $currency),
                'tip'  => $title . $daysLeft,
            ],
            BudgetOutcome::GoalReached => [
                'pill' => bccomp($excess, '0', 2) > 0 ? '+' . $this->money->moneyShort($excess, $currency) . ' sobre la meta' : 'Meta alcanzada',
                'tip'  => $title,
            ],
            BudgetOutcome::Met => [
                'pill' => bccomp($row->remaining(), '0', 2) > 0 ? $this->money->moneyShort($row->remaining(), $currency) . ' de sobra' : 'Justo en el límite',
                'tip'  => $title,
            ],
            BudgetOutcome::GoalMissed => [
                'pill' => 'Faltaron ' . $this->money->moneyShort($row->remaining(), $currency),
                'tip'  => $title,
            ],
            BudgetOutcome::Running => [
                'pill' => 'En curso',
                'tip'  => 'Se evalúa al terminar ' . $row->period()->label(),
            ],
            BudgetOutcome::Pending => [
                'pill' => 'Por empezar',
                'tip'  => $row->usualAmount !== null ? 'Importe especial: normalmente ' . $this->money->money($row->usualAmount, $currency) : $title,
            ],
            BudgetOutcome::AllMet, BudgetOutcome::MostlyMet, BudgetOutcome::PartlyMet, BudgetOutcome::RarelyMet
                => throw new \LogicException(sprintf('La situación %s es de un resumen, no de un periodo suelto.', $outcome->value)),
        };
    }

    /**
     * Resumen (tira): todo cumplido, el periodo que falló («Sem. del 19 oct»)
     * o cuántos («Te pasaste en 6»). El tooltip los nombra, hasta 6.
     *
     * @return array{pill: string, tip: string}
     */
    private function summarySituation(BudgetRow $row): array
    {
        $failed = $row->failed;
        if ($failed === []) {
            return ['pill' => $row->outcome->title(), 'tip' => $row->outcome->title()];
        }

        $verb = $row->budget->isExpense() ? 'Te pasaste en' : 'No llegaste en';
        if (\count($failed) === 1) {
            return ['pill' => self::capitalize($failed[0]->name()), 'tip' => $verb . ' ' . $failed[0]->labelWithArticle()];
        }

        return [
            'pill' => $verb . ' ' . \count($failed),
            'tip'  => \count($failed) <= 6
                ? $verb . ': ' . self::join(array_map(fn (BudgetPeriod $period) => $period->name(), $failed))
                : $verb . ' ' . \count($failed) . ' de ' . $row->closed . ' ' . $row->budget->getFrequency()->unitPlural(),
        ];
    }

    private function currency(Budget $budget): string
    {
        return $budget->getAccount()->getCurrency();
    }

    /** Mayúscula inicial y el resto en minúscula, como el filtro capitalize de Twig. */
    private static function capitalize(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_strtolower(mb_substr($text, 1));
    }

    /**
     * «a», «a y b», «a, b y c», como `join(', ', ' y ')` de Twig.
     *
     * @param list<string> $items
     */
    private static function join(array $items): string
    {
        if (\count($items) <= 1) {
            return implode('', $items);
        }

        return implode(', ', \array_slice($items, 0, -1)) . ' y ' . $items[\count($items) - 1];
    }
}
