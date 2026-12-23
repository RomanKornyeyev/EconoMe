import { Controller } from '@hotwired/stimulus';
import { WaveBackdrop, WAVE_DEFAULTS } from '../js/wave_backdrop.js';

/**
 * Cabecera con ola animada (components/_wave_header.html.twig).
 *
 * Solo conecta el dibujo (assets/js/wave_backdrop.js) con el DOM: lo crea al
 * aparecer la cabecera y lo destruye al irse. El canvas va dentro del target
 * `backdrop`, la capa de fondo que recorta la ola a las esquinas redondeadas;
 * la cabecera en sí no recorta, para que un desplegable que se meta algún día
 * entre sus acciones no quede cortado.
 *
 * Cada ajuste del dibujo es un value, con los mismos valores por defecto que
 * WAVE_DEFAULTS. `seed` da una ola distinta por página; speed, lines,
 * amplitude, spread y alpha los escribe el parcial con las preferencias del
 * usuario. Cambiar cualquiera en caliente repinta la ola: así funciona la
 * vista previa de Mi cuenta > Preferencias (banner_preferences_controller.js).
 * La paleta no es un value: es data-palette en la cabecera, y la resuelve CSS.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ['backdrop'];
  static values = {
    seed:      { type: String,  default: WAVE_DEFAULTS.seed },
    lines:     { type: Number,  default: WAVE_DEFAULTS.lines },
    speed:     { type: Number,  default: WAVE_DEFAULTS.speed },
    amplitude: { type: Number,  default: WAVE_DEFAULTS.amplitude },
    spread:    { type: Number,  default: WAVE_DEFAULTS.spread },
    width:     { type: Number,  default: WAVE_DEFAULTS.width },
    alpha:     { type: Number,  default: WAVE_DEFAULTS.alpha },
    fade:      { type: Boolean, default: WAVE_DEFAULTS.fade },
    still:     { type: Boolean, default: WAVE_DEFAULTS.still },
  };

  connect() {
    this.wave = new WaveBackdrop(this.element, {
      container: this.hasBackdropTarget ? this.backdropTarget : this.element,
      ...this.options,
    });
  }

  disconnect() {
    this.wave?.destroy();
    this.wave = null;
  }

  get options() {
    return {
      seed: this.seedValue,
      lines: this.linesValue,
      speed: this.speedValue,
      amplitude: this.amplitudeValue,
      spread: this.spreadValue,
      width: this.widthValue,
      alpha: this.alphaValue,
      fade: this.fadeValue,
      still: this.stillValue,
    };
  }

  // Stimulus llama a los *ValueChanged también antes de connect(): sin ola
  // todavía, no hay nada que repintar.
  refresh() { this.wave?.setOptions(this.options); }
  seedValueChanged()      { this.refresh(); }
  linesValueChanged()     { this.refresh(); }
  speedValueChanged()     { this.refresh(); }
  amplitudeValueChanged() { this.refresh(); }
  spreadValueChanged()    { this.refresh(); }
  widthValueChanged()     { this.refresh(); }
  alphaValueChanged()     { this.refresh(); }
  fadeValueChanged()      { this.refresh(); }
  stillValueChanged()     { this.refresh(); }
}
