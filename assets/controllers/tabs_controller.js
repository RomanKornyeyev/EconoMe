import { Controller } from '@hotwired/stimulus';

/**
 * Pestañas sin recargar (Mi cuenta: Perfil / Preferencias).
 *
 * El servidor pinta ya la pestaña activa (?tab=… en la URL), así que al
 * cargar no hay salto. Al cambiar de pestaña se reescribe ?tab= en la URL
 * sin recargar: recargar o volver desde otra página deja la misma abierta.
 *
 * Marcado: cada pestaña es un <button role="tab" data-tabs-target="tab"
 * data-tabs-name-param="…" data-action="tabs#select keydown->tabs#key">;
 * cada panel, un elemento data-tabs-target="panel" data-tab-name="…" con
 * `hidden` si no es el activo. La primera pestaña no lleva ?tab= en la URL.
 */
export default class extends Controller {
  static targets = ['tab', 'panel'];

  select({ params: { name } }) {
    this.show(name);
  }

  // Flechas izquierda/derecha entre pestañas (patrón ARIA de pestañas).
  key(event) {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
    event.preventDefault();
    const index = this.tabTargets.indexOf(event.currentTarget);
    const step = event.key === 'ArrowRight' ? 1 : -1;
    const next = this.tabTargets[(index + step + this.tabTargets.length) % this.tabTargets.length];
    this.show(next.dataset.tabsNameParam);
    next.focus();
  }

  show(name) {
    this.tabTargets.forEach(tab => {
      const active = tab.dataset.tabsNameParam === name;
      tab.classList.toggle('active', active);
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
    });
    this.panelTargets.forEach(panel => {
      panel.hidden = panel.dataset.tabName !== name;
    });

    const url = new URL(window.location.href);
    if (name === this.tabTargets[0]?.dataset.tabsNameParam) {
      url.searchParams.delete('tab');
    } else {
      url.searchParams.set('tab', name);
    }
    history.replaceState(history.state, '', url);
  }
}
