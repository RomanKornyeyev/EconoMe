import { Controller } from '@hotwired/stimulus';

const XHR = { 'X-Requested-With': 'XMLHttpRequest' };
const SPINNER = '<div class="modal-body p-5 text-center"><span class="spinner-border spinner-border-sm" role="status"></span></div>';

/**
 * Retardo de «Al guardar» mientras se escribe el importe: corto, para que la
 * barra siga al importe casi a cada tecla (antes, 250 ms).
 */
const PREVIEW_DELAY = 150;

/** Hueco mínimo entre dos cifras de las llaves de importe del detalle, en px. */
const SPAN_LABEL_GAP = 6;
/** Lo que una cifra desplazada tiene que seguir bajo su llave, en px. */
const SPAN_LABEL_ANCHOR = 8;

/**
 * Modal de la página de presupuestos: detalle, alta y edición (fechas e importe).
 *
 * Un único #budgetModal cuyo contenido entero (cabecera incluida) pinta el
 * servidor: GET con XHR a budget_show, budget_new o budget_edit, que responden
 * JSON {ok, body} (ver BudgetController::modalResponse()). Mismo esquema que
 * category-modal:
 *   data-action="budget-modal#open" data-budget-modal-url-param="…"
 * En escritorio, el detalle se abre con el botón «Ver detalle» de la fila de la
 * tabla, que no es pulsable entera; en móvil, cada fila de la lista es el botón.
 *
 * Al guardar no se pinta nada: el servidor deja el flash y se recarga la página.
 * Un 422 devuelve el formulario con sus errores.
 *
 * Los tooltips de Bootstrap del contenido (los segmentos de la tira y las llaves
 * de importe del detalle) se inician al pintarlo y se cierran al cambiarlo:
 * tooltips.js solo inicia los que hay en la página al cargarla. Las cifras de
 * las llaves se colocan midiendo (#fitSpans).
 *
 * En la edición, además:
 *   · «Al guardar» se pide al servidor (budget_preview) al escribir o al
 *     cambiar las fechas, el alcance o el periodo: la lógica de tramos vive solo
 *     en PHP. Con un importe a medio escribir responde 204 y se deja el que
 *     había; al cambiarlo, la barra se desliza de donde estaba (#swapPreview);
 *   · el alcance cambia el rótulo del periodo y su explicación (toggleApply);
 *   · al cambiar las fechas se desactivan los periodos de «solo» y «desde» que
 *     quedan fuera (syncPeriods). Fechas e historial se pliegan con el
 *     collapse de Bootstrap, sin JS propio;
 *   · «Quitar» un cambio del historial se guarda al momento y repinta el modal
 *     (post). Como la tabla de detrás queda obsoleta, la página se recarga al
 *     cerrar;
 *   · eliminar se confirma en el propio pie (showPane): Bootstrap no apila
 *     modales, así que no se puede abrir #confirm-modal encima.
 *
 * No hay vista de página completa. Si falla la carga se avisa dentro del modal;
 * si falla el envío, se rescata con un envío nativo, que el servidor resuelve
 * volviendo a la lista con un flash.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['modal', 'content'];

  #seq = 0;         // invalida una carga en vuelo si se pide otra antes
  #previewSeq = 0;  // ídem para el resumen
  #previewTimer = null;
  #dirty = false;   // algo se guardó sin recargar (post): recargar al cerrar
  #spansObserver = null;

  connect() {
    this.modalTarget.addEventListener('hidden.bs.modal', this.#onHidden);
  }

  disconnect() {
    this.modalTarget.removeEventListener('hidden.bs.modal', this.#onHidden);
    clearTimeout(this.#previewTimer);
    this.#disposeTooltips();
    this.#spansObserver?.disconnect();
  }

  /** Botón de ver detalle, de alta o de editar: abre su contenido en el modal. */
  async open({ params }) {
    const seq = ++this.#seq;
    this.#setContent(SPINNER);
    window.bootstrap.Modal.getOrCreateInstance(this.modalTarget).show();

    try {
      const response = await fetch(params.url, { headers: XHR });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const { body } = await response.json();
      if (seq !== this.#seq) return;
      this.#render(body);
    } catch {
      if (seq === this.#seq) this.#error('No se pudo cargar el formulario.');
    }
  }

  /** Envío del formulario del modal (alta o edición). */
  async submit(event) {
    event.preventDefault();
    const form = event.target;

    if (!form.checkValidity()) {
      form.classList.add('was-validated');
      return;
    }

    const buttons = this.contentTarget.querySelectorAll('[type="submit"]');
    buttons.forEach(button => { button.disabled = true; });

    let data;
    try {
      const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: XHR });
      data = await response.json();
    } catch {
      // Respuesta inesperada (500, sesión caducada…): el envío normal la resuelve.
      form.submit();
      return;
    }

    if (data.body) {
      this.#render(data.body);
      return;
    }

    window.location.reload();
  }

  // ── Alta ──────────────────────────────────────────────────────────────

  /** Ámbito: la categoría solo hace falta con «Una categoría». */
  toggleScope() {
    const scope = this.contentTarget.querySelector('input[name$="[scope]"]:checked')?.value;
    const row = this.contentTarget.querySelector('[data-budget-category-row]');
    if (row) row.hidden = scope !== 'category';
  }

  /**
   * Frecuencia: inicio y fin se eligen en periodos de esa frecuencia («semana
   * del 9 nov 2026», «oct–dic 2026»), así que se rehacen sus opciones con los
   * periodos que trae data-budget-periods (BudgetType::periodOptions()). Se
   * agrupan por año salvo los anuales (`grouped`).
   */
  changeFrequency(event) {
    const all = JSON.parse(event.target.dataset.budgetPeriods);
    const own = all.frequencies[event.target.value];
    if (!own) return;

    const start = this.contentTarget.querySelector('select[name$="[start]"]');
    const end = this.contentTarget.querySelector('select[name$="[end]"]');
    if (start) {
      this.#fillPeriods(start, own, own.periods.filter(([key]) => key <= own.lastStart),
        ([key]) => (key === own.current ? all.today : key));
    }
    if (end) this.#fillPeriods(end, own, own.periods, ([, , last]) => last);
  }

  /**
   * Inicio o fin elegidos a mano: su fecha es la que se conserva al cambiar de
   * frecuencia. Se guarda aparte para no ir derivando con cada cambio
   * (noviembre → semana del 26 oct → octubre).
   */
  anchor(event) {
    event.target.dataset.budgetAnchor = event.target.selectedOptions[0]?.dataset.anchor ?? '';
  }

  // ── Edición ───────────────────────────────────────────────────────────

  /**
   * Fechas: el periodo de «solo» y «desde» tiene que caer dentro, así que se
   * desactivan los de fuera y, si el elegido queda fuera, se pasa al primero que
   * vale. Todos son claves 'Y-m-d' de la misma frecuencia (el fin, la de su
   * último periodo): se comparan como cadenas. Lo valida también el servidor.
   */
  syncPeriods() {
    const form = this.contentTarget.querySelector('form[data-budget-preview-url]');
    const start = form?.querySelector('select[name$="[start]"]')?.value;
    const period = form?.querySelector('select[name$="[period]"]');
    if (!start || !period) return;

    const end = form.querySelector('select[name$="[end]"]')?.value ?? '';
    for (const option of period.options) {
      option.disabled = option.value < start || (end !== '' && option.value > end);
    }
    if (period.selectedOptions[0]?.disabled) {
      const first = [...period.options].find(option => !option.disabled);
      if (first) first.selected = true;
    }
  }

  /**
   * Alcance: «Todo el historial» no lleva periodo; «solo» y «desde» lo rotulan
   * distinto. Debajo, la explicación del elegido.
   */
  toggleApply() {
    const scope = this.contentTarget.querySelector('input[name$="[scope]"]:checked')?.value;
    const row = this.contentTarget.querySelector('[data-budget-period-row]');
    if (row) {
      row.hidden = scope === 'all';
      const label = row.querySelector('label');
      if (label) label.textContent = scope === 'once' ? 'Periodo' : 'A partir de';
    }
    for (const hint of this.contentTarget.querySelectorAll('[data-budget-scope-hint]')) {
      hint.hidden = hint.dataset.budgetScopeHint !== scope;
    }
  }

  /** «Al guardar»: lo calcula el servidor con el formulario tal cual. */
  preview() {
    const form = this.contentTarget.querySelector('form[data-budget-preview-url]');
    if (!form) return;

    clearTimeout(this.#previewTimer);
    this.#previewTimer = setTimeout(() => this.#loadPreview(form), PREVIEW_DELAY);
  }

  /**
   * Acción del modal de edición que se guarda al momento y lo repinta: quitar un
   * cambio del historial. El servidor devuelve el modal entero.
   */
  async post({ params }) {
    const body = new FormData();
    body.append('_token', params.token);

    try {
      const response = await fetch(params.url, { method: 'POST', body, headers: XHR });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const data = await response.json();
      this.#dirty = true;
      this.#render(data.body);
    } catch {
      window.location.reload();
    }
  }

  /** Pie del modal: acciones, o la confirmación de eliminar. */
  showPane({ params }) {
    for (const pane of this.contentTarget.querySelectorAll('[data-budget-pane]')) {
      pane.hidden = pane.dataset.budgetPane !== params.pane;
    }
  }

  // ── Interno ───────────────────────────────────────────────────────────

  /**
   * Rehace un desplegable de periodos (agrupados por año si own.grouped) y elige
   * el que contiene su fecha guardada (o el primero; o «Sin fecha de fin» si no
   * tenía). periods: [inicio, etiqueta, último día]; anchorOf: fecha a conservar
   * de cada uno.
   */
  #fillPeriods(select, own, periods, anchorOf) {
    if (!('budgetAnchor' in select.dataset)) {
      select.dataset.budgetAnchor = select.selectedOptions[0]?.dataset.anchor ?? '';
    }
    const anchor = select.dataset.budgetAnchor;
    const placeholder = select.querySelector('option[value=""]');

    select.replaceChildren(...(placeholder ? [placeholder] : []));
    let group = null;
    let chosen = null;
    for (const period of periods) {
      const [key, label] = period;
      const year = key.slice(0, 4);
      if (own.grouped && group?.label !== year) {
        group = document.createElement('optgroup');
        group.label = year;
        select.append(group);
      }
      const option = new Option(key === own.current ? `${label} (en curso)` : label, key);
      option.dataset.anchor = anchorOf(period);
      (group ?? select).append(option);
      if (anchor && key <= anchor) chosen = option;
    }

    if (!anchor && placeholder) {
      placeholder.selected = true;
    } else {
      (chosen ?? select.querySelector('option:not([value=""])')).selected = true;
    }
  }

  async #loadPreview(form) {
    const target = this.contentTarget.querySelector('[data-budget-preview]');
    if (!target) return;
    const seq = ++this.#previewSeq;

    try {
      const response = await fetch(form.dataset.budgetPreviewUrl, { method: 'POST', body: new FormData(form), headers: XHR });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      // 204: importe que aún no vale («0», «12a»). Se queda el que había.
      if (response.status === 204) return;
      const html = await response.text();
      if (seq === this.#previewSeq) this.#swapPreview(target, html);
    } catch {
      // Es una ayuda: si falla, se queda el resumen anterior y se puede guardar igual.
    }
  }

  /**
   * Pinta «Al guardar» nuevo sin que su barra salte: cada pieza que ya estaba
   * (lo llevado, el exceso, la línea del límite y la marca del de antes) se
   * pone donde estaba y, en el siguiente pintado, pasa a donde queda; la
   * transición la pone app.css. Así la barra sigue al importe mientras se
   * escribe. Sus estilos en línea son solo su ancho o su posición.
   */
  #swapPreview(target, html) {
    const parts = root => {
      const bar = root.querySelector('.budget-bar');
      const [fill, over] = bar?.querySelectorAll('.progress-bar') ?? [];
      return { fill, over, limit: bar?.querySelector('.budget-bar__limit'), was: bar?.querySelector('.budget-bar__was') };
    };
    const before = Object.fromEntries(Object.entries(parts(target))
      .filter(([, element]) => element)
      .map(([key, element]) => [key, element.getAttribute('style')]));

    target.innerHTML = html;

    const moved = Object.entries(parts(target)).filter(([key, element]) => element && key in before);
    const after = moved.map(([, element]) => element.getAttribute('style'));
    moved.forEach(([key, element]) => element.setAttribute('style', before[key]));
    void target.offsetWidth; // fija el punto de partida antes de moverlas
    moved.forEach(([, element], i) => element.setAttribute('style', after[i]));
  }

  #render(html) {
    this.#setContent(html);
    for (const element of this.contentTarget.querySelectorAll('[data-bs-toggle="tooltip"]')) {
      window.bootstrap.Tooltip.getOrCreateInstance(element);
    }
    this.#fitSpans();
    this.toggleScope();
    this.syncPeriods();
    // Tras un 422 el formulario vuelve con lo que se había puesto (importe o
    // fechas nuevas): que «Al guardar» lo refleje.
    if (this.contentTarget.querySelector('form[data-budget-preview-url]')) {
      this.preview();
    }
    if (window.matchMedia('(min-width: 768px)').matches) {
      this.contentTarget.querySelector('input[name$="[amount]"]')?.focus();
    }
  }

  #error(message) {
    this.#setContent(`
      <div class="modal-header">
        <h5 class="modal-title" id="budgetModalLabel">Presupuesto</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body p-4"><p class="text-danger text-center mb-0"></p></div>`);
    this.contentTarget.querySelector('p').textContent = message;
  }

  /** Cambia el contenido del modal sin dejar tooltips abiertos y huérfanos. */
  #setContent(html) {
    this.#disposeTooltips();
    this.#spansObserver?.disconnect();
    this.contentTarget.innerHTML = html;
  }

  /**
   * Cifras de las llaves de importe del detalle («500 €» bajo enero–mayo). Van
   * centradas en su llave, aunque no quepan, pero sin salirse de la tira. Si
   * una pisaría a otra, se aparta a un lado mientras siga en parte bajo su
   * llave; si no hay sitio, se oculta (queda en el tooltip de la llave y en
   * «Importes»). Se colocan primero la del periodo en curso y después las de
   * las llaves más anchas, así que las que se apartan o se pierden son las de
   * las llaves estrechas. Depende del ancho: se rehace al cambiar (al abrirse
   * el modal, al girar el móvil).
   */
  #fitSpans() {
    const spans = this.contentTarget.querySelector('.budget-spans');
    if (!spans) return;

    const fit = () => {
      const labels = [...spans.querySelectorAll('.budget-spans__label')];
      for (const label of labels) {
        label.style.transform = '';
        label.style.visibility = '';
      }
      const bounds = spans.getBoundingClientRect();
      const order = labels
        .map(label => ({ label, current: label.closest('.budget-spans__item--current') !== null, width: label.parentElement.offsetWidth }))
        .sort((a, b) => (b.current - a.current) || (b.width - a.width));

      const placed = [];
      for (const { label } of order) {
        const box = label.getBoundingClientRect();
        const anchor = label.parentElement.getBoundingClientRect();
        const width = box.width;
        // Dónde puede empezar: centrada, o justo a un lado de cada una ya puesta.
        const left = [box.left, ...placed.flatMap(other => [other.left - SPAN_LABEL_GAP - width, other.right + SPAN_LABEL_GAP])]
          .map(start => Math.min(Math.max(start, bounds.left), bounds.right - width))
          .filter(start => start < anchor.right - SPAN_LABEL_ANCHOR && start + width > anchor.left + SPAN_LABEL_ANCHOR)
          .filter(start => !placed.some(other => start < other.right + SPAN_LABEL_GAP && start + width > other.left - SPAN_LABEL_GAP))
          .sort((a, b) => Math.abs(a - box.left) - Math.abs(b - box.left))[0];

        if (left === undefined) {
          label.style.visibility = 'hidden';
          continue;
        }
        if (left !== box.left) label.style.transform = `translateX(${left - box.left}px)`;
        placed.push({ left, right: left + width });
      }
    };

    // Avisa nada más observar y cada vez que cambia el ancho.
    this.#spansObserver = new ResizeObserver(fit);
    this.#spansObserver.observe(spans);
  }

  #disposeTooltips() {
    for (const element of this.contentTarget.querySelectorAll('[data-bs-toggle="tooltip"]')) {
      window.bootstrap.Tooltip.getInstance(element)?.dispose();
    }
  }

  #onHidden = () => {
    this.#disposeTooltips();
    if (this.#dirty) window.location.reload();
  };
}
