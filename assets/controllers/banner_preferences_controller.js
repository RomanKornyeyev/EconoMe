import { Controller } from '@hotwired/stimulus';

/**
 * Mi cuenta > Preferencias > Cabecera (profile/_preferences.html.twig).
 *
 * Vista previa en vivo: cada cambio del formulario se aplica al momento a la
 * cabecera de la página y a la miniatura de la tarjeta «Onda», sin guardar.
 * Para eso basta con tocar atributos: los data-wave-header-*-value (Stimulus
 * repinta la ola), data-palette (la ola relee los colores) y, para el efecto,
 * el propio data-controller de la cabecera (quitarlo apaga la ola).
 *
 * «Descartar» vuelve a lo guardado (form.reset(): los valores iniciales de los
 * campos son los guardados) y solo se activa con cambios sin guardar.
 * «Valores por defecto» marca las opciones de UserSettings::BANNER_DEFAULTS
 * (la «Normal» de cada ajuste), que también hay que guardar. Por eso el
 * value de cada radio tiene que escribirse igual que el valor por defecto en
 * JSON (1.3, 1, 60…): Twig y json_encode los escriben igual. El servidor limpia lo que llega (ver
 * UserSettings::setBannerPreferences), así que aquí no se valida nada.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['preview', 'paletteLabel', 'waveSettings', 'discard'];
  static values = { defaults: Object };

  static NUMBERS = ['speed', 'alpha', 'lines', 'amplitude', 'spread'];

  connect() {
    // La cabecera con ola de la página (solo hay una)
    this.header = document.querySelector('header.wave-header');
    this.saved = this.snapshot();
    this.update();
  }

  // Al salir de la página sin guardar no hay nada que deshacer: la cabecera
  // de la siguiente sale con lo guardado.

  update() {
    const prefs = this.read();

    if (this.hasPaletteLabelTarget) {
      const checked = this.element.querySelector('input[name="banner[palette]"]:checked');
      this.paletteLabelTarget.textContent = checked?.dataset.label ?? '';
    }
    if (this.hasWaveSettingsTarget) this.waveSettingsTarget.hidden = prefs.effect !== 'wave';

    // La miniatura enseña siempre la onda, aunque esté elegido «Ninguno»
    this.previewTargets.forEach(el => this.paint(el, prefs));
    if (this.header) {
      this.paint(this.header, prefs);
      this.toggleWave(this.header, prefs.effect === 'wave');
    }

    if (this.hasDiscardTarget) this.discardTarget.disabled = this.snapshot() === this.saved;
  }

  discard() {
    this.element.reset();
    this.update();
  }

  restoreDefaults() {
    const fields = this.element.elements;
    Object.entries(this.defaultsValue).forEach(([key, value]) => {
      const field = fields.namedItem(`banner[${key}]`);
      if (field) field.value = value;
    });
    this.update();
  }

  // Estado del formulario, ya con números
  read() {
    const data = new FormData(this.element);
    const prefs = {};
    Object.keys(this.defaultsValue).forEach(key => {
      const value = data.get(`banner[${key}]`) ?? this.defaultsValue[key];
      prefs[key] = this.constructor.NUMBERS.includes(key) ? Number(value) : value;
    });
    return prefs;
  }

  snapshot() {
    const data = new FormData(this.element);
    data.delete('_token');
    return new URLSearchParams(data).toString();
  }

  paint(el, prefs) {
    el.dataset.palette = prefs.palette;
    this.constructor.NUMBERS.forEach(key => {
      el.setAttribute(`data-wave-header-${key}-value`, prefs[key]);
    });
  }

  toggleWave(el, on) {
    const controllers = (el.dataset.controller ?? '').split(/\s+/).filter(name => name && name !== 'wave-header');
    if (on) controllers.push('wave-header');
    if (controllers.length) el.dataset.controller = controllers.join(' ');
    else delete el.dataset.controller;
  }
}
