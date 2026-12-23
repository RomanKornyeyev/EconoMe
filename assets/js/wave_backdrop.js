/**
 * WaveBackdrop: dibuja en un <canvas> un haz de líneas que ondulan, el fondo
 * animado de las cabeceras con ola (components/_wave_header.html.twig).
 *
 * Va aparte del controlador (wave_header_controller.js) para que el dibujo no
 * dependa de Stimulus: el controlador solo lo crea, le pasa opciones y lo
 * destruye.
 *
 * - Colores, opacidad y grosor salen de variables CSS del elemento anfitrión
 *   (--wave-c1/2/3, --wave-alpha, --wave-width; ver general.css), así que el
 *   tema claro/oscuro y la paleta se resuelven en CSS. Al cambiar data-bs-theme
 *   en <html> o data-palette en el anfitrión se releen y se redibuja.
 * - La forma sale de una semilla: la misma semilla da siempre la misma ola,
 *   así cada página tiene la suya.
 * - Solo anima cuando se ve: se para fuera de pantalla, con la pestaña oculta
 *   y con «reducir movimiento» en el sistema (entonces se dibuja una vez, quieta).
 */

const TAU = Math.PI * 2;
const reducedMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');

export const WAVE_DEFAULTS = Object.freeze({
    lines: 60,       // líneas del haz en escritorio; en pantallas estrechas se pintan menos
    speed: 1.3,      // 0 = quieta
    amplitude: 1,    // cuánto suben y bajan
    spread: 1,       // cuánto se abre el haz
    width: 1,        // multiplica --wave-width
    alpha: 1,        // multiplica --wave-alpha
    fade: true,      // desvanecer a la izquierda, donde va el texto
    still: false,    // forzar quieta, como con «reducir movimiento»
    seed: 'econome',
});

// PRNG con semilla (cyrb-like + mulberry32): reproducible y sin dependencias.
function hashString(s) {
    let h = 1779033703 ^ s.length;
    for (let i = 0; i < s.length; i++) {
        h = Math.imul(h ^ s.charCodeAt(i), 3432918353);
        h = (h << 13) | (h >>> 19);
    }
    return h >>> 0;
}

function mulberry32(a) {
    return function () {
        a |= 0;
        a = (a + 0x6D2B79F5) | 0;
        let t = Math.imul(a ^ (a >>> 15), 1 | a);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

export class WaveBackdrop {
    /**
     * @param {HTMLElement} host       Elemento del que se leen las variables CSS y cuyo tamaño se sigue.
     * @param {object}      options    Ver WAVE_DEFAULTS. Además, `container`: dónde se inserta el
     *                                 canvas (por defecto, el propio host).
     */
    constructor(host, { container = host, ...options } = {}) {
        this.host = host;
        this.opts = { ...WAVE_DEFAULTS, ...options };

        this.canvas = document.createElement('canvas');
        this.canvas.className = 'wave-header__canvas';
        this.canvas.setAttribute('aria-hidden', 'true');
        container.prepend(this.canvas);
        this.ctx = this.canvas.getContext('2d');

        this.t = 0;
        this.last = 0;
        this.w = 0;
        this.h = 0;
        this.visible = true;
        this.frame = null;
        this.tick = this.tick.bind(this);

        this.reseed();
        this.readColors();

        // Responsive: el canvas sigue el tamaño de la cabecera.
        this.resizeObserver = new ResizeObserver(() => this.resize());
        this.resizeObserver.observe(host);

        // Pausa fuera de pantalla y con la pestaña oculta.
        this.intersectionObserver = new IntersectionObserver(([entry]) => {
            this.visible = entry.isIntersecting;
            this.sync();
        });
        this.intersectionObserver.observe(host);
        this.onVisibility = () => this.sync();
        document.addEventListener('visibilitychange', this.onVisibility);

        // Tema (color_mode.js cambia data-bs-theme en <html>) y paleta
        // (data-palette en el anfitrión; la cambia en vivo Mi cuenta > Preferencias).
        this.themeObserver = new MutationObserver(() => {
            this.readColors();
            this.draw();
        });
        this.themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
        this.themeObserver.observe(host, { attributes: true, attributeFilter: ['data-palette'] });

        this.onMotionPref = () => this.sync();
        reducedMotionQuery.addEventListener('change', this.onMotionPref);
    }

    destroy() {
        cancelAnimationFrame(this.frame);
        this.frame = null;
        this.resizeObserver.disconnect();
        this.intersectionObserver.disconnect();
        this.themeObserver.disconnect();
        document.removeEventListener('visibilitychange', this.onVisibility);
        reducedMotionQuery.removeEventListener('change', this.onMotionPref);
        this.canvas.remove();
    }

    setOptions(options) {
        const seedChanged = options.seed !== undefined && options.seed !== this.opts.seed;
        Object.assign(this.opts, options);
        if (seedChanged) this.reseed();
        this.readColors();
        this.sync();
        this.draw();
    }

    // Parámetros de la ola derivados de la semilla.
    reseed() {
        const r = mulberry32(hashString(String(this.opts.seed)));
        this.p = {
            f1: 0.5 + r() * 0.5,  ph1: r() * TAU, s1: 0.20 + r() * 0.15,  // ondulación principal
            f2: 1.1 + r() * 0.9,  ph2: r() * TAU, s2: 0.12 + r() * 0.12,  // ondulación secundaria
            f3: 0.45 + r() * 0.5, ph3: r() * TAU, s3: 0.08 + r() * 0.08,  // dónde se abre, se cierra o se cruza el haz
            f4: 0.8 + r() * 0.8,  ph4: r() * TAU, s4: 0.15 + r() * 0.1,   // torsión entre líneas
            center: 0.5 + r() * 0.15,
            twist: 1.5 + r() * 2.5,
        };
        this.t = r() * 100;  // cada ola arranca en un punto distinto de su animación
    }

    readColors() {
        const cs = getComputedStyle(this.host);
        // El navegador normaliza cualquier color CSS al asignarlo a fillStyle:
        // queda en #rrggbb o rgba(...), fáciles de leer.
        const toRgb = (value) => {
            this.ctx.fillStyle = '#000';
            this.ctx.fillStyle = value.trim() || '#3b82f6';
            const v = this.ctx.fillStyle;
            if (v.startsWith('#')) return [1, 3, 5].map(i => parseInt(v.slice(i, i + 2), 16));
            return v.match(/[\d.]+/g).slice(0, 3).map(Number);
        };
        this.colors = ['--wave-c1', '--wave-c2', '--wave-c3'].map(name => toRgb(cs.getPropertyValue(name)));
        this.baseAlpha = parseFloat(cs.getPropertyValue('--wave-alpha')) || 0.5;
        this.baseWidth = parseFloat(cs.getPropertyValue('--wave-width')) || 1;
        this.buildGradient();
    }

    buildGradient() {
        const w = this.w || 1;
        const [c1, c2, c3] = this.colors;
        const rgba = (c, a) => `rgba(${c[0]},${c[1]},${c[2]},${a})`;
        const g = this.ctx.createLinearGradient(0, 0, w, 0);
        if (this.opts.fade) {
            // En pantallas estrechas el texto ocupa más proporción: desvanecido más largo.
            const fadeEnd = w < 600 ? 0.55 : 0.32;
            g.addColorStop(0, rgba(c1, 0));
            g.addColorStop(fadeEnd * 0.4, rgba(c1, 0.15));
            g.addColorStop(fadeEnd, rgba(c1, 1));
        } else {
            g.addColorStop(0, rgba(c1, 1));
        }
        g.addColorStop(0.65, rgba(c2, 1));
        g.addColorStop(1, rgba(c3, 1));
        this.gradient = g;
    }

    resize() {
        const rect = this.host.getBoundingClientRect();
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        this.w = rect.width;
        this.h = rect.height;
        this.canvas.width = Math.round(rect.width * dpr);
        this.canvas.height = Math.round(rect.height * dpr);
        this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        this.buildGradient();
        this.draw();
    }

    get animating() {
        return !this.opts.still
            && this.opts.speed > 0
            && !reducedMotionQuery.matches
            && this.visible
            && !document.hidden;
    }

    sync() {
        if (this.animating && !this.frame) {
            this.last = performance.now();
            this.frame = requestAnimationFrame(this.tick);
        } else if (!this.animating && this.frame) {
            cancelAnimationFrame(this.frame);
            this.frame = null;
        }
    }

    tick(now) {
        // Tope por si el navegador congela la pestaña: sin él, la ola daría un salto al volver.
        const dt = Math.min((now - this.last) / 1000, 0.1);
        this.last = now;
        this.t += dt * this.opts.speed;
        this.draw();
        this.frame = this.animating ? requestAnimationFrame(this.tick) : null;
    }

    draw() {
        const { ctx, w, h, p, opts, t } = this;
        if (!w || !h) return;
        ctx.clearRect(0, 0, w, h);

        // En pantallas estrechas, menos líneas: se apelotonan y gastan menos.
        const n = Math.max(6, Math.round(opts.lines * Math.min(1, Math.max(0.5, w / 1100))));
        const step = w < 600 ? 5 : 4;
        const amp = opts.amplitude;
        const spread = 0.9 * opts.spread;

        ctx.strokeStyle = this.gradient;
        ctx.lineWidth = this.baseWidth * opts.width;
        ctx.lineJoin = 'round';

        for (let i = 0; i < n; i++) {
            const u = n === 1 ? 0 : i / (n - 1) - 0.5;  // -0.5 … 0.5: posición de la línea en el haz
            // Las líneas centrales brillan más: es la «cresta» luminosa.
            ctx.globalAlpha = Math.min(1, this.baseAlpha * opts.alpha * (0.3 + 0.7 * Math.exp(-(u * u) / 0.03)));
            ctx.beginPath();
            for (let x = 0; x <= w + step; x += step) {
                const nx = x / w;
                const center = p.center
                    + amp * 0.20 * Math.sin(TAU * p.f1 * nx + p.ph1 + t * p.s1)
                    + amp * 0.10 * Math.sin(TAU * p.f2 * nx + p.ph2 - t * p.s2);
                // Cuando env pasa por 0 el haz se cierra en un punto y las líneas se cruzan (el «pliegue»).
                const env = 0.25 + 0.75 * Math.sin(TAU * p.f3 * nx + p.ph3 + t * p.s3);
                const twist = amp * 0.06 * Math.sin(TAU * p.f4 * nx + u * p.twist + p.ph4 + t * p.s4);
                const y = h * (center + u * spread * env + twist);
                if (x === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            }
            ctx.stroke();
        }
        ctx.globalAlpha = 1;
    }
}
