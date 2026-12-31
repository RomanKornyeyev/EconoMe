import { Controller } from '@hotwired/stimulus';

// Los mismos de .dash-chart__dot (general.css): el recuadro repite la clave de
// color de la leyenda. El azul contrasta en tema claro y en oscuro.
const INCOME_COLOR = 'rgba(75, 192, 130, 0.8)';
const EXPENSE_COLOR = 'rgba(240, 149, 149, 0.8)';
const NET_COLOR = '#3d8bfd';

// Gris neutro translúcido: se ve en los dos temas sin tener que repintar al
// cambiar de uno a otro.
const neutral = (alpha) => `rgba(128, 128, 128, ${alpha})`;

/**
 * Gráfico de flujo de caja (components/_chart_bar.html.twig): ingresos y gastos
 * en barras y el neto de cada mes en una línea.
 *
 * Se monta sobre la tarjeta del gráfico y se encarga de:
 *
 *  - Construir el Chart.js con la serie de 12 meses que llega en los *-value.
 *  - Recortarla a los 6 meses del período o dejarla entera. Por defecto, 6
 *    meses en móvil y año en escritorio; a partir de ahí manda lo que elija el
 *    usuario.
 *  - Al situarse en un mes (en cualquier punto de su columna, no solo sobre una
 *    barra), resaltarlo y enseñar sus tres cifras en un recuadro HTML. Los meses
 *    que aún no han llegado traen el neto a null y no responden.
 *  - Redimensionar cuando se muestra la pestaña que lo contiene: Chart.js mide
 *    0 px dentro de un .tab-pane oculto, así que un gráfico que nace escondido
 *    sale aplastado si no se le avisa. Si no hay pestañas, el evento no llega
 *    y no pasa nada.
 *
 * Chart.js llega como global desde el CDN (partials/assets/_chartjs.html.twig).
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['canvas', 'rangeButton', 'tip', 'tipMonth', 'tipIncome', 'tipExpense', 'tipNet'];

  static values = {
    // { labels, income, expense, net, summaries }, todos de 12 elementos.
    // summaries: { month, income, expense, net }, textos ya formateados.
    monthly: Object,
    // [mesInicial, mesFinal] 1-based de la vista corta
    window: Array,
  };

  connect() {
    if (typeof Chart === 'undefined' || !this.hasCanvasTarget) return;

    this.range = window.matchMedia('(min-width: 992px)').matches ? 'year' : 'window';

    this.#build();
    this.#syncRangeButtons();

    this.onTabShown = () => {
      if (this.canvasTarget.offsetParent !== null) this.chart?.resize();
    };
    document.addEventListener('shown.bs.tab', this.onTabShown);
  }

  disconnect() {
    document.removeEventListener('shown.bs.tab', this.onTabShown);
    this.chart?.destroy();
  }

  /** Cambia entre los 6 meses del período y el año entero. */
  setRange(event) {
    const range = event.currentTarget.dataset.range;
    if (!this.chart || range === this.range) return;

    this.range = range;

    // En táctil el mes sigue activo tras tocar el botón, y con el recorte
    // nuevo su índice sería el de otro mes.
    this.chart.setActiveElements([]);
    this.chart.tooltip.setActiveElements([], { x: 0, y: 0 });

    this.series = this.#slicedSeries();
    this.chart.data.labels = this.series.labels;
    this.chart.data.datasets[0].data = this.series.income;
    this.chart.data.datasets[1].data = this.series.expense;
    this.chart.data.datasets[2].data = this.series.net;
    this.chart.update();

    this.#syncRangeButtons();
  }

  /** Serie completa o recortada a la ventana del período, según el rango. */
  #slicedSeries() {
    if (this.range === 'year') return this.monthlyValue;

    const [from, to] = this.windowValue;
    return Object.fromEntries(
      Object.entries(this.monthlyValue).map(([key, serie]) => [key, serie.slice(from - 1, to)]),
    );
  }

  /** Índice del mes señalado, o null si no hay ninguno o aún no ha llegado. */
  #activeMonth(chart) {
    const index = chart.tooltip?.getActiveElements()[0]?.index;
    return index !== undefined && this.series.net[index] !== null ? index : null;
  }

  /** Rellena el recuadro con el mes señalado y lo coloca junto a su columna. */
  #renderTip(chart) {
    const tip = this.tipTarget;
    const index = this.#activeMonth(chart);

    tip.classList.toggle('is-visible', index !== null);
    if (index === null) return;

    const summary = this.series.summaries[index];
    const net = this.series.net[index];
    this.tipMonthTarget.textContent = summary.month;
    this.tipIncomeTarget.textContent = summary.income;
    this.tipExpenseTarget.textContent = summary.expense;
    this.tipNetTarget.textContent = summary.net;
    this.tipNetTarget.classList.toggle('text-success', net > 0);
    this.tipNetTarget.classList.toggle('text-danger', net < 0);

    // A la derecha de la columna; si no cabe, a la izquierda. Nunca encima del
    // mes que se está mirando, salvo que no haya sitio en ningún lado.
    const { left, width } = this.#monthColumn(chart, index);
    const gap = 8;
    let x = left + width + gap;
    if (x + tip.offsetWidth > chart.width) x = left - gap - tip.offsetWidth;
    x = Math.max(0, Math.min(x, chart.width - tip.offsetWidth));

    tip.style.transform = `translate(${Math.round(x)}px, ${Math.round(chart.chartArea.top)}px)`;
  }

  /** Franja horizontal que ocupa un mes en el lienzo. */
  #monthColumn(chart, index) {
    const { x } = chart.scales;
    const width = x.width / this.series.labels.length;
    return { left: x.getPixelForValue(index) - width / 2, width };
  }

  #syncRangeButtons() {
    this.rangeButtonTargets.forEach((button) => {
      const active = button.dataset.range === this.range;
      button.classList.toggle('btn-secondary', active);
      button.classList.toggle('btn-outline-secondary', !active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  #build() {
    this.series = this.#slicedSeries();
    const { labels, income, expense, net } = this.series;

    // Fondo suave en la columna del mes señalado, por detrás de las barras.
    const monthHighlight = {
      id: 'monthHighlight',
      beforeDatasetsDraw: (chart) => {
        const index = this.#activeMonth(chart);
        if (index === null) return;

        const { left, width } = this.#monthColumn(chart, index);
        const { top, bottom } = chart.chartArea;
        chart.ctx.save();
        chart.ctx.fillStyle = neutral(0.14);
        chart.ctx.fillRect(left, top, width, bottom - top);
        chart.ctx.restore();
      },
    };

    this.chart = new Chart(this.canvasTarget.getContext('2d'), {
      type: 'bar',
      data: {
        labels,
        datasets: [
          {
            label: 'Ingresos',
            data: income,
            backgroundColor: INCOME_COLOR,
            borderRadius: 4,
            barPercentage: 0.6,
            order: 1,
          },
          {
            label: 'Gastos',
            data: expense,
            backgroundColor: EXPENSE_COLOR,
            borderRadius: 4,
            barPercentage: 0.6,
            order: 1,
          },
          {
            type: 'line',
            label: 'Neto',
            data: net,
            borderColor: NET_COLOR,
            backgroundColor: NET_COLOR,
            borderWidth: 2,
            pointRadius: 3,
            pointHoverRadius: 5,
            // Curva sin rebotes: no pasa por valores que no existen, como un
            // neto negativo entre dos meses en positivo.
            cubicInterpolationMode: 'monotone',
            order: 0, // por delante de las barras
          },
        ],
      },
      plugins: [monthHighlight],
      options: {
        responsive: true,
        // El alto lo fija el contenedor .dash-chart: proporción fija en
        // escritorio, altura fija en móvil.
        maintainAspectRatio: false,
        // El canvas es un mapa de bits: si su caja cae en una fracción de
        // píxel —y cae, porque la cabecera de la página ya arranca en .781— el
        // navegador lo reescala entero y sus rótulos salen borrosos. Pintando
        // al doble de densidad el remuestreo deja de notarse. Son 4 veces más
        // píxeles de un gráfico pequeño: irrelevante.
        devicePixelRatio: Math.max(2, window.devicePixelRatio || 1),
        // Responde la columna entera del mes, no solo las barras.
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            position: 'bottom',
            labels: {
              boxWidth: 10,
              padding: 16,
              font: { size: 12 },
              // Sin esto manda `order` y el neto saldría el primero.
              sort: (a, b) => a.datasetIndex - b.datasetIndex,
              // Sin borde: el trazo de la línea agrandaría el cuadro del neto.
              generateLabels: (chart) => Chart.defaults.plugins.legend.labels
                .generateLabels(chart).map((item) => ({ ...item, lineWidth: 0 })),
            },
          },
          // El recuadro es HTML: sigue el tema y alinea los importes.
          tooltip: { enabled: false, external: ({ chart }) => this.#renderTip(chart) },
        },
        scales: {
          x: { grid: { display: false }, ticks: { font: { size: 12 } } },
          y: {
            // El cero, más marcado: con el neto ya no es siempre el borde.
            grid: { color: ({ tick }) => neutral(tick?.value === 0 ? 0.5 : 0.12) },
            ticks: { callback: (v) => (Math.abs(v) >= 1000 ? v / 1000 + 'k' : v), font: { size: 12 } },
            border: { display: false },
          },
        },
      },
    });
  }
}
