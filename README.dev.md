# README dev

Notas técnicas de EconoMe para quien toca el código. Para instalar, ver [README.md](README.md); para desplegar, [DEPLOY.md](DEPLOY.md).

Formato changelog: lo más reciente arriba.

---

## v1.9.4 — Pequeñas mejoras de uso

«Recuérdame» sale marcado por defecto en el login.

- Si el login falla se respeta lo que eligió el usuario. `form_login` redirige y
  el POST se pierde, así que `RememberMeChoiceListener` guarda la elección en
  sesión y `SecurityController::login()` la lee. Sin esto, quien lo desmarca en
  un equipo compartido y falla la contraseña se lo encontraría marcado otra vez.
- `failure_forward: true` evitaría el listener, pero al recargar tras un fallo el
  navegador pregunta si reenviar el formulario.

En el flujo de caja, la leyenda de Chart.js se sustituye por botones HTML con
casilla, uno por serie, dentro de la caja del gráfico (la tarjeta no crece).

- Lo que se ve de entrada lo dice el `aria-pressed` de cada botón en
  `_chart_bar.html.twig`; el neto nace oculto. La elección no se guarda: al
  recargar vuelve a lo de la plantilla.
- El recuadro del mes da siempre las tres cifras: las lee de `summaries`, no de
  las series visibles.
- El color de cada serie está ya en un solo sitio, `.dash-series--*` en
  `general.css`; el controlador lo lee de ahí.

## v1.9.3 — Flujo de caja

El gráfico de barras del dashboard (`_chart_bar.html.twig` +
`chart_bar_controller.js`) suma la línea del neto y un recuadro por mes.

- El neto de los meses que aún no han llegado va a `null`, no a 0: la línea se
  corta en el mes actual (o en el último con movimientos, si los hay con fecha
  futura) y esos meses no abren recuadro.
- El recuadro es HTML (`tooltip.external` de Chart.js), no el del lienzo: sigue
  el tema y alinea los importes, que llegan ya formateados con `|money`. Por eso
  el partial pide ahora `year` y `currency`.
- Los colores de las series están en dos sitios que tienen que ir a juego: las
  constantes del controlador y `.dash-chart__dot--*` en `general.css`.

## v1.9.2 — Cambio de licencia

Hasta la v1.9.1 incluida rige la AGPL-3.0; desde esta versión, PolyForm
Noncommercial 1.0.0. Quien tenga una versión anterior conserva la AGPL para ella.

- `LICENSE.md` es el texto oficial sin cambios, precedido por la línea
  `Required Notice:`. El prefijo no se toca: la licencia obliga a conservar las
  líneas que empiezan así.
- Los PRs se aceptan sin firmar nada: las condiciones están en
  [CONTRIBUTING.md](CONTRIBUTING.md) y la plantilla de PR las enlaza.
- Los componentes de terceros mantienen su licencia, también
  `assets/js/color_mode.js` (Bootstrap, CC BY 3.0): no quitar su cabecera.

## v1.9.1 — Nueva navegación en móvil y ajustes de la cabecera

### Barra inferior en móvil

Por debajo de `lg` (992 px) ya no hay menú lateral: arriba quedan título, tema y
perfil, y los enlaces a las vistas van en una barra fija abajo (`.bottom-nav`).
Sin sesión no hay barra; arriba salen Login y Registro. En escritorio los
enlaces siguen arriba, con la vista actual marcada igual que en la barra.

- Los enlaces se definen una sola vez, en `partials/_nav_links.html.twig`, que
  pinta las dos variantes (`top` y `bottom`). Una vista nueva se añade ahí.
- `<html class="has-bottom-nav">` (con sesión) activa `--bottom-nav-space`, el
  hueco que ocupa la barra. Lo usan el relleno del final de la página, el
  `scroll-padding-bottom` (anclas y foco de teclado) y `.dash-fab`. **Cualquier
  cosa nueva fija abajo tiene que sumarlo**; sin barra vale 0.
- `.dash-fab` lleva ya su propia posición; antes cada plantilla repetía
  `position-fixed bottom-0 end-0 m-3`, que con `!important` no dejaba moverlo.
- Capas: desplegables de la página (1000) < barra (1010) < barra superior (1020)
  < `.dash-fab` (1030) < paneles y modales.
- La letra se ajusta al ancho de la barra (`cqi`), así que las cinco etiquetas
  caben desde 320 px; con menos sitio (plegables cerrados, letra muy ampliada)
  quedan solo los iconos. En móvil apaisado es más baja, con el icono al lado del texto.

**Sigue sin `viewport-fit=cover`** (ver v1.8.0): iOS ya coloca lo fijo por encima
de la barra de inicio, y con `cover` hay un fallo de WebKit con lo fijo abajo en
apps instaladas (https://bugs.webkit.org/show_bug.cgi?id=254868). La barra suma
`env(safe-area-inset-bottom)` en `bottom`, no en `padding`, como pide Chrome para
Android de borde a borde; donde no aplica, vale 0.

**Lo fijo se coloca respecto al viewport, y un contenido que se sale lo
ensancha** en móvil. Por eso `.global-container` lleva
`grid-template-columns: minmax(0, 1fr)`, y la portada recorta ahí sus halos (el
`overflow-x: clip` de `html` no bastaba). Si la barra aparece descentrada en una
vista, buscar qué elemento es más ancho que la pantalla.

### Apariencia: menos controles

«Apertura» sale de «Avanzado» y va en los ajustes principales, detrás de
«Velocidad»; en «Avanzado» queda solo «Líneas». «Intensidad» (`alpha`) y
«Amplitud» (`amplitude`) no se usaban y sus controles están **comentados, no
borrados**, en `profile/_appearance.html.twig`. Todo lo demás sigue igual: las
claves en `UserSettings::BANNER_*`, sus opciones en `options` y los values del
controlador de la ola.

- Al no enviarse, guardar el formulario descarta un `alpha` o `amplitude` que
  hubiera guardado de antes (el setter reemplaza el array entero). Hasta ese
  guardado, la cabecera los sigue aplicando: `getResolvedBannerPreferences()` no
  sabe qué controles se ven.
- La vista previa usa el valor por defecto para lo que no está en el formulario
  (`read()` en `banner_preferences_controller.js`), que es justo lo que quedará
  al guardar.
- Para recuperarlos: descomentar el bloque y volver a poner sus claves en
  `advancedOpen`.

## v1.9.0 — Cabeceras renovadas

### Cabecera con ola

Fondo animado para las cabeceras de página: un haz de líneas que ondula, dibujado
en un `<canvas>` sin dependencias. Nació como maqueta suelta
(`claude/maqueta-olas.html`, fuera de git), con un panel para afinar los valores.

Piezas:

- `templates/components/_wave_header.html.twig`: el parcial. `title`, `subtitle`
  y `seed` opcionales, y bloques `heading` (para un `<h1>` propio, como el de
  Recurrentes) y `actions` (lo de la derecha). Sin acciones basta un `include`;
  con ellas, `embed`. Dentro del bloque hay que volver a importar las macros:
  las importadas fuera no llegan.
- `assets/js/wave_backdrop.js`: el dibujo (clase `WaveBackdrop` y
  `WAVE_DEFAULTS`). No depende de Stimulus.
- `assets/controllers/wave_header_controller.js`: solo crea y destruye la ola.
  Es lazy. Cada ajuste es un value con el valor por defecto de `WAVE_DEFAULTS`;
  si un value cambia en caliente, la ola se repinta: esa es la puerta para el
  futuro panel de ajustes.
- `general.css`, sección «Cabecera con ola»: fondo y variables `--wave-*` por
  tema, y `.wave-header__highlight`, la palabra en dos tonos del título («Hola,
  Román» en Mi cuenta) con el degradado de la ola.

Cómo funciona:

- **Forma:** cada línea es una suma de senos con un desfase que depende de su
  posición en el haz. Cuando la envolvente pasa por cero, el haz se cierra y las
  líneas se cruzan: es el «pliegue». Los parámetros salen de un PRNG con semilla
  (mulberry32), así que la misma semilla da siempre la misma ola. Cada página
  pasa la suya; Movimientos y Recurrentes comparten `movimientos`, y la ficha de
  cuenta y `account/empty` comparten `cuenta`, para que la ola no cambie al
  pasar de una a otra.
- **Tema:** los colores se leen de `--wave-c1/2/3`, `--wave-alpha` y
  `--wave-width` del anfitrión. Un `MutationObserver` sobre `data-bs-theme` de
  `<html>` los relee al cambiar de tema. Para cambiar la paleta basta con tocar
  el CSS.
- **Legibilidad:** el degradado del trazo es transparente a la izquierda y llega
  al color completo hacia el 32 % del ancho (el 55 % por debajo de 600 px), que
  es donde va el texto.
- **Coste:** solo anima si se ve (`IntersectionObserver`), con la pestaña
  visible y sin `prefers-reduced-motion`; si no, se dibuja una vez, quieta. Por
  debajo de 1100 px pinta menos líneas (hasta la mitad) y el canvas no pasa de
  DPR 2.
- **Recorte:** las esquinas redondeadas las recorta `.wave-header__backdrop`
  (`overflow: hidden`), no la cabecera. Así un desplegable que se meta en
  `actions` no queda cortado.

### Las cabeceras de página

Dashboard, Movimientos, Recurrentes, Presupuestos, Categorías y Cuenta llevan
título, subtítulo y «Tour guiado» en la ola. Mi cuenta la lleva sin tour, con
el saludo como título visible; el `<h1>` conserva «Mi cuenta» oculto para el
lector de pantalla. La fila de controles (cuenta,
periodo, «Nuevo…») queda debajo, sin cambios visibles. Dos detalles en esas
filas:

- Sin el título, la cuenta va primero en el HTML y sobran los `order-*`: el
  orden del tabulador coincide con el visual.
- El contenedor del botón «Nuevo…» lleva el `d-none` (antes lo llevaba solo el
  botón). Vacío en móvil, dejaba un hueco que, con el `gap`, separaba de más la
  fila.

`tour.help_button()` es ahora solo el botón de texto «Tour guiado», con estilo
de `.wave-header__action`: en reposo, texto secundario y sin caja; caja de botón
al pasar por encima. El botón redondo con «?» desapareció, y con él la regla
`.dash-header .btn.rounded-circle`.

### Fuera «Duplicar» movimiento

No se usaba y añadía un botón más a cada fila del listado. Se quitó de la tabla,
de las tarjetas del móvil y del modal de detalle, junto con la macro
`partials/macros/_tx_duplicate.html.twig`. En `tx_quick_add_controller.js` el clic
delegado en `document` queda solo para «Editar», y se fueron `#fillFrom()`,
`#setType()` y `#flashDate()`. En `date_picker_controller.js` sobraban
`setDate()`, `getDate()` y `visibleElement`, que solo usaba duplicar.

### Apariencia: preferencias de la cabecera y tema

Mi cuenta tiene tres pestañas, y cada una es su propia página: Perfil en
`/perfil` (`app_profile_index`), Amigos en `/perfil/amigos`
(`app_friends_index`, en `FriendshipController`) y Apariencia en
`/perfil/apariencia` (`app_profile_appearance`). La antigua `/amigos` redirige
con un 301 (`config/routes.yaml`), y `/perfil/` a `/perfil`
(`CatchAllController`). La última se llama «Apariencia» porque hoy solo hay ajustes
visuales: `/perfil/preferencias` queda libre para una futura pestaña de
preferencias no visuales (notificaciones, idioma…). Lo que sí sigue llamándose
`banner_preferences` (columna, entidad, `banner_preferences_controller.js`) son
las preferencias de la cabecera como dato. La cabecera con ola y las pestañas (enlaces, como
en Movimientos / Recurrentes) van en `profile/_header.html.twig`, compartido por
las tres. Guardar la cabecera es un POST a `app_profile_banner` que vuelve a
Apariencia.

- **Datos:** columna JSON `user_settings.banner_preferences`, solo con lo que el
  usuario ha cambiado (`[]` = todo por defecto). Valores por defecto, rangos y
  opciones en las constantes `BANNER_*` de `UserSettings`; el setter limpia lo
  que recibe (claves desconocidas fuera, números ajustados a rango, fuera lo
  que coincide con el valor por defecto). El formulario no valida: lo hace la
  entidad, y `getResolvedBannerPreferences()` vuelve a limpiar al leer.
- **Cabecera:** `_wave_header.html.twig` escribe las preferencias en los
  `data-wave-header-*-value` y la paleta en `data-palette`. Con el efecto
  «Ninguno» no pone el controlador: queda solo el fondo.
- **Paletas:** reglas `[data-palette="…"]` en `general.css`, por tema, que
  valen para cualquier elemento (también las muestras redondas del formulario).
  La ola relee los colores al cambiar `data-palette` en su cabecera. Una paleta
  nueva pide su regla CSS y su entrada en `BANNER_CHOICES` y en la lista de
  `profile/_appearance.html.twig`.
- **Controles:** cada ajuste numérico se elige entre 3 o 4 opciones (control
  segmentado, `.banner-segmented`), definidas en `options` de
  `profile/_appearance.html.twig`; la «Normal» es el valor por defecto. Se
  marca la opción más cercana a lo guardado, por si hay un valor que no
  coincide con ninguna. Los rangos de la entidad siguen siendo la red de
  seguridad: todas las opciones caben en ellos.
- **Vista previa en vivo:** `banner_preferences_controller.js` solo toca
  atributos de la cabecera de la página y de la miniatura: los values (Stimulus
  repinta), `data-palette` y el `data-controller` para encender o apagar la ola.
  «Descartar» es `form.reset()`, porque los valores iniciales del formulario son
  los guardados.
- **Tema:** los botones de Apariencia llevan el mismo `data-bs-theme-value`
  que el desplegable de la barra. `color_mode.js` marca ahora todos los del tema
  activo, así ambos selectores van a la par, y solo devuelve el foco al botón de
  la barra si se eligió desde su desplegable.
- Los valores por defecto viven en dos sitios: `UserSettings::BANNER_DEFAULTS`
  y `WAVE_DEFAULTS` (`wave_backdrop.js`). Hay que cambiarlos a la vez.

## v1.8.0 — EconoMe en el móvil

### Foto de perfil: fuera SVG

`Image` sin `mimeTypes` acepta cualquier `image/*`, y con nuestra versión de
Symfony eso incluye SVG. Un SVG puede llevar `<script>`: en un `<img>` no se
ejecuta, pero abierto directamente (`/media/users/profile_photo/…svg`) corre en
nuestro dominio con la sesión de quien lo abra. Y la foto la ven los amigos.

- `ProfilePhotoManager::EXTENSIONS` es la lista única (JPG, PNG, WebP, GIF →
  extensión). `ProfileType` la usa para `mimeTypes` y para el `accept` del input.
- `storeForUser()` saca la extensión del tipo real del contenido y lanza
  `InvalidArgumentException` si no está en la lista. Antes, si no reconocía el
  tipo, usaba la extensión del nombre que manda el navegador: un `foto.html`
  habría acabado servido como HTML desde `public/`. El formulario ya lo para;
  esto es por si algún día llega una foto por otro camino.
- Tests: `tests/Service/ProfilePhotoManagerTest.php` (servicio y formulario, con
  ficheros reales: SVG con script, SVG llamado `.png`, HTML llamado `.jpg`).

**Al desplegar**, comprobar que no hay ninguno subido de antes:
`find /var/www/EconoMe/public/media/users -type f ! -iname '*.jpg' ! -iname '*.jpeg' ! -iname '*.png' ! -iname '*.webp' ! -iname '*.gif'`.

### PWA: instalable en el móvil

Hecha a mano, sin bundle (`spomky-labs/pwa-bundle` trae Workbox y configuración
para cosas que no usamos: push, sincronización en segundo plano, modo offline
real). Si algún día hacen falta, ahí sí compensa.

Ficheros, todos con URL fija (sin `asset()` ni hash, porque el manifest y el
service worker la necesitan estable):

- `public/manifest.webmanifest`: nombre, iconos, `display: standalone`.
- `public/icons/`: `icon-192`/`icon-512` (esquinas redondeadas, fondo
  transparente), `icon-maskable-512` (la «E» dentro de la zona segura, para que
  Android la recorte a su forma) y `apple-touch-icon` (180 px, cuadrado entero:
  iOS redondea solo y no admite transparencia). Más `public/favicon.ico`, que no
  había. **Son provisionales**: si llega un logo, se reemplazan con los mismos
  nombres y tamaños.
- `public/sw.js`: el service worker, con alcance `/`.
- `public/offline.html`: lo que enseña sin conexión. Autocontenida (CSS
  dentro, sin CDN): solo puede usar lo que el service worker tiene en caché.
- `assets/js/pwa.js`: registra el service worker al cargar la página.
- `base.html.twig`: `<link rel="manifest">`, iconos, `theme-color` y las
  `<meta>` de Apple (`apple-mobile-web-app-*`; la de `capable` va doble, con
  `mobile-web-app-capable`, porque Chrome avisa si solo está la de Apple).

**El service worker no cachea páginas ni `/assets/`.** Las páginas son datos
personales con sesión: cachearlas daría saldos viejos y dejaría datos en el
móvil tras cerrar sesión. `/assets/` ya lo cachea el navegador un año (v1.5.8),
y guardarlo también en el service worker solo haría crecer una caché con los
hashes de cada despliegue. Así que solo intercepta navegaciones: red siempre y,
si falla, `offline.html`. Con *navigation preload*, la petición de la página
sale sin esperar a que arranque el service worker, así que no añade latencia.
`fetch` de Stimulus y estáticos ni pasan por él. **Tampoco las navegaciones
POST** (formularios que recargan la página): si la red se corta a medias, el
servidor puede haber guardado ya el envío, y `offline.html`, que recarga al
volver la red, lo reenviaría. De paso, el service worker nunca ve el cuerpo de
un POST (contraseñas incluidas).

**Para quitarlo** (si un día da problemas en producción): no basta con borrar
`sw.js`, porque los móviles que ya lo tienen siguen usándolo. Hay que publicar
en su lugar uno que se desregistre:

```js
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil((async () => {
    await Promise.all((await caches.keys()).map((key) => caches.delete(key)));
    await self.registration.unregister();
})()));
```

y quitar el registro de `pwa.js`. El navegador comprueba `sw.js` en cada
navegación, sin pasar por su caché HTTP, así que el cambio llega en la siguiente
visita.

Al tocar `sw.js` u `offline.html`, **subir `VERSION`** en `sw.js`: el navegador
instala el nuevo, `activate` borra la caché anterior y `skipWaiting` +
`clients.claim` hacen que mande ya, sin esperar a cerrar todas las pestañas.

`color_mode.js` reescribe `<meta name="theme-color">` con el fondo del tema
activo (`#ffffff` / `#212529`), para que la barra de estado del móvil cuadre con
la página. La `<meta>` tiene que ir antes que `color_mode.js` en el `<head>`.

En iOS no hay aviso de «Instalar»: se instala con Compartir → «Añadir a pantalla
de inicio». `apple-mobile-web-app-status-bar-style: default` y sin
`viewport-fit=cover`: iOS deja la página dentro de la zona segura (notch y barra
de inicio) y no hace falta `env(safe-area-inset-*)` en el CSS.

Requiere HTTPS (`localhost` y `127.0.0.1` cuentan como seguros). Para probar en
el móvil durante el desarrollo, hace falta un túnel HTTPS o el servidor
desplegado. En Chrome de escritorio: DevTools → Application → Manifest y
Service workers; marcar «Offline» en Network y recargar enseña `offline.html`.

---

## v1.7.0 — Mejoras en presupuestos

### Editar el importe en periodos cerrados

«Solo» y «desde» del modal de edición ofrecen el rango del alta
(`BudgetEditType::periodChoices()`, desde `earliest()`: 1 de enero del año
anterior o el inicio del presupuesto), agrupados por año. Los que caen fuera de
las fechas los sigue desactivando `syncPeriods` y rechazando `validate()`.
`BudgetEditor::amountPreview()` calcula `flips` con cualquier alcance que llegue
a un cerrado (antes, solo con «todo el historial») y `current` también con
«desde» un periodo anterior al en curso. Decisión 46 de la ficha.

### El detalle, siempre del año

`BudgetController::show()` evalúa el detalle con `month = 0` (el año de la
vista) aunque se mire un mes: tira, «Periodos» y «Movimientos» son del año.
`year` y `month` siguen llegando a la plantilla para que «Volver» desde
Movimientos regrese al mes que se miraba. Decisión 47 de la ficha.

### Descarga de movimientos en Excel

`transaction_export` (`TransactionController::export()`) devuelve un `.xlsx`
con los movimientos que da el listado con la misma query, todos, sin paginar.
Lee los filtros con `listFilters()` (los de `readFilters()` más el mes en curso
si no viene ninguno) y el orden con `readSort()`, los mismos que `index()`: si
cada uno llevara su versión, el Excel no cuadraría con la tabla. El dashboard la
enlaza con las fechas de su periodo y su orden (`exportUrl` en los dos
controladores).

- La hoja la monta `TransactionExporter` con PhpSpreadsheet
  (`phpoffice/phpspreadsheet`; en el servidor, `php-zip` y `php-gd`). Columnas:
  fecha, nombre, descripción, categoría, importe con signo y divisa (sin el
  tipo: lo dice el signo). Fechas e importes, como valores de Excel; los textos, siempre como texto explícito,
  para que un nombre que empiece por «=» no se convierta en fórmula.
- Los movimientos se recorren con `toIterable()` y la categoría en la misma
  consulta (`addSelect('cat')`).
- El botón (`transaction/_export_button.html.twig`) va dentro de `normalBar`,
  así que bulk-select lo oculta al seleccionar. Sin movimientos, desactivado.

---

## v1.6.0 — Presupuestos

Límites de gasto y metas de ingreso por cuenta. El diseño completo (reglas,
decisiones y alternativas descartadas) está en `claude/presupuestos.md`; aquí,
solo lo que hay que saber para tocar el código.

**Vocabulario.** La pantalla, la ficha y el código usan las mismas palabras; si
algo nuevo encaja en una, que se llame así:

| Palabra | Qué es | Código |
|---|---|---|
| **Estado** | Ciclo de vida hoy: vigente, por empezar, finalizado (columna y filtro «Estado») | `Budget::isUpcoming()` / `hasEnded()`, `BudgetFilter::STATUS_*` |
| **Situación** | Cómo va o cómo quedó: vas bien, vas rápido, te has pasado, ¡cumplido!… (columna «Situación», etiqueta del panel) | `BudgetOutcome`, `BudgetLabels::situation()` |
| Estado de un cambio de importe | Vigente, programado o anterior (historial de importes) | `AmountChange::status()` |
| Estado de un segmento | Cumplido, no cumplido, en curso, por venir o hueco (tira) | `BudgetRow::SEGMENT_*` |

- **`src/Budget/`**: `BudgetPeriod` (periodos de calendario: semana de lunes a
  domingo, mes, trimestre natural…), `AmountSchedule` (tramos de importe con sus
  invariantes: es el único sitio que las garantiza), `BudgetEvaluator` (lo llevado
  por periodo y su situación, en una sola consulta por cuenta:
  `TransactionRepository::dailyTotalsByCategory`) y `BudgetEditor` (crear,
  unicidad y editar fechas e importe con su «Al guardar»). Tests en
  `tests/Budget/`.
- **Editar fechas e importe va en un solo envío** (`BudgetEditType` →
  `BudgetEdit`): primero las fechas (`AmountSchedule::withValidity()`) y luego
  el importe. No hay «Finalizar»: para dejar de usarlo se le pone fin.
  - Los periodos del importe no se recortan por las fechas guardadas, que
    pueden cambiar en el mismo envío: `budget-modal#syncPeriods` desactiva los
    que quedan fuera y el `Callback` del formulario los rechaza.
  - Ese `Callback` necesita el presupuesto: `constraints` es una opción
    perezosa que lo lee al resolverse; fuera de esa closure, `Options` ya no se
    puede consultar.
  - El resumen de las fechas lo calcula `ValidityChange` (periodos que entran y
    salen, importe inicial, cambios descartados).
- **El importe no es un campo de `Budget`**: son las filas de `budget_amount`.
  `Budget::applySchedule()` las sincroniza reutilizando las de la misma fecha,
  porque Doctrine inserta antes de borrar y chocaría con el índice único.
- **`category` va con `ON DELETE CASCADE`** (no `SET NULL`): borrar una categoría
  borra sus presupuestos, y la confirmación de borrado lo avisa.
- **Eliminar un presupuesto es un borrado lógico** (`budget.deleted_at`,
  `Budget::softDelete()`), como las cuentas.
  - Todas las consultas de `BudgetRepository` lo filtran, también la de
    unicidad: uno eliminado no impide crear otro igual. `find()` no filtra.
  - `BudgetController` da 404 con uno eliminado en todas sus rutas
    (`visible()`). Una ruta nueva con `{id}` tiene que llamarlo.
  - Borrar la categoría o la cuenta sí lo borra de verdad (CASCADE).
- **La página es una tabla por periodo** que reutiliza `BudgetEvaluator::panel()`,
  como el panel del dashboard. Los filtros están en `BudgetFilter`, y los años y
  meses del selector en `BudgetCalendar`. Las filas, ya evaluadas, se paginan
  con KnpPaginator sobre un array (`partials/_pagination_bar.html.twig`).
  Detalle, alta y edición van en un solo modal (`budget_modal_controller.js`).
- **El detalle lleva tres pestañas** (Periodos, Importes, Movimientos), de las de
  Bootstrap. Los datos los prepara `BudgetRow`:
  - `startedPeriods()`: los periodos de «Periodos»;
  - `amountSpans()`: las llaves de importe bajo la tira;
  - `validityInView()`: las fechas de «Movimientos».
  - Los movimientos salen de `TransactionRepository::forBudget()`, con el mismo
    criterio que la evaluación. Se listan los 50 más recientes
    (`BudgetController::DETAIL_MOVEMENTS`); el resto, con «Abrir en
    Movimientos».
  - Las cifras de las llaves se colocan midiendo, en el controlador
    (`#fitSpans`, con un `ResizeObserver`): se apartan o se ocultan si se pisan.
  - El controlador inicia también los tooltips del modal, porque `tooltips.js`
    solo inicia los que hay al cargar la página.
  - «Importes» es el mismo historial que el del modal de edición
    (`budget/_amount_history.html.twig`, con `editable` para «Quitar»). Las
    listas de los dos modales son `.budget-list`.
  - También se abre desde las filas del panel del dashboard, con el mismo
    contenedor (`budget/_modal.html.twig`) y `budget-modal` envolviendo la
    tarjeta. `budget_show?from=dashboard` hace que «Abrir en Movimientos»
    vuelva al dashboard (sin `back=budget`), y `back()` acepta el Referer del
    dashboard tras eliminar.
- **El modal de edición** pliega fechas e historial con el collapse de
  Bootstrap, sin JS propio. Lo que hay que saber:
  - El importe usa `bootstrap_5_layout` (`{% form_theme form.amount … %}`) y
    no el tema de la app, que pone etiqueta flotante en los `MoneyType`: aquí
    la etiqueta va encima y el placeholder (el importe de ahora) se ve.
  - Los alcances son radios `.btn-check` en un control segmentado
    (`.budget-segmented`), en el orden del formulario: desde, solo, todo.
  - Tras «Quitar», el servidor lo devuelve con el historial abierto
    (`historyOpen`).
  - Ojo con `hidden` y `.d-flex` en el mismo elemento: el `display`
    `!important` de la utilidad le gana a `[hidden]` y no se oculta. El
    `hidden` va en un envoltorio (la fila del periodo, los paneles del pie).
- **Selector de periodo compartido**: `partials/_period_selector.html.twig`, con
  el dashboard. Va dentro de una cabecera `.dash-header`, de la que saca el
  reparto en móvil.
- **Enum `App\Enum\Frequency`**: `RecurringTransaction::FREQ_*` apuntan a él. La
  columna de recurrentes sigue siendo una cadena.
- **«Al guardar» se calcula en el servidor** (`budget_preview`; hasta el
  08/12/2026 se llamaba «Qué va a pasar»): la lógica de tramos no se duplica
  en JS. Usa el formulario sin CSRF y con `allow_extra_fields`: el navegador
  envía también `_token`, y sin esa opción el formulario salía inválido y el
  resumen nunca se actualizaba.
  - Con un importe que aún no vale («0», «12a») responde **204** y el modal deja
    el resumen que tenía, para que no parpadee a cada tecla.
  - La barra sigue al importe: al pintar el resumen nuevo, `#swapPreview` pone
    cada pieza de la barra donde estaba y la transición de `app.css` la
    desliza. Solo es presentación.
- **El cambio de importe exige alcance y periodo en el formulario**
  (`BudgetEditType::validate()`; el periodo, salvo con «todo el historial»).
  El controlador da ambos por buenos: sin periodo, `new \DateTimeImmutable(null)`
  es hoy y el cambio caería en el periodo en curso.
- **Inicio y fin del alta se eligen por periodo** (valor `Y-m-d` de su inicio),
  desde el 1 de enero del año anterior: `BudgetType::periodOptions()`. Los
  periodos de todas las frecuencias viajan en `data-budget-periods` y el JS
  rehace los desplegables al cambiar de frecuencia; el servidor pinta los de la
  frecuencia que llega en el POST.
- **Los textos de cómo va un presupuesto viven en `BudgetLabels`** (etiqueta y
  tooltip del panel y la tabla, cifra, cabecera, KPI, el resultado de cada
  periodo en el detalle y el periodo en curso de «Al guardar»).
  En Twig es el global `budget_labels`.
  - Devuelve texto plano, nunca HTML: Twig lo escapa y pone el formato.
  - Sus `match` sobre `BudgetOutcome` no tienen `default`: una situación nueva
    da error hasta tener texto, y `tests/Budget/BudgetLabelsTest.php` lo caza.
  - Fuera quedan los textos de configuración y acciones (vigencia, próximos
    cambios, solapamiento, confirmaciones, flash).
- **Importes: `App\Service\MoneyFormatter`**, también como filtros de Twig:
  `|money(currency)` («1.234,56 €»), `|money_short(currency)` («526 €»,
  «109,36 €») y `|amount_short` («526»). Es la única fuente en presupuestos;
  el resto de la app sigue con `number_format` en sus plantillas.
- En el dashboard, el KPI «Presupuestos» sustituye a «Recurrentes activos»; los
  recurrentes pasan a la píldora de la tarjeta de balance en todos los tamaños.
- **Despliegue**: migraciones `Version20261111151255` y `Version20261203120000`
  (`budget.deleted_at`), y `asset-map:compile` (hay un controller nuevo y cambia
  `styles/app.css`).

---

## v1.5.8 — Páginas más rápidas y sesión de 1 hora

### Caché del navegador: estáticos propios con hash

Tras desplegar la v1.5.7, las páginas con caché pasaron de ~150 a ~220 ms. No
era el PHP: medido en local en modo prod, antes y después de sus dos commits, el
TTFB es el mismo (±4 ms). Era la caché HTTP.

Apache sirve los estáticos **sin `Cache-Control` ni `Expires`**. Así, el
navegador aplica la caché heurística: da por fresco un fichero durante el 10 %
del tiempo que lleva sin cambiar (`Last-Modified`). Lo que no se toca en semanas
sale de caché sin preguntar. Lo recién desplegado se revalida (petición + `304`)
en cada navegación. La v1.5.7 tocó dos ficheros de todas las páginas:
`css/general.css`, que bloquea el pintado, y `@symfony/stimulus-bundle/controllers.js`
(cambia al añadir un controller y está en la cadena de módulos que retrasa
`DOMContentLoaded`). En Movimientos, además, `date_range` y `tx_filters`. Con
HTTP/1.1, cada revalidación es un viaje de ida y vuelta (~30 ms con conexión
abierta, ~100 ms si hay que abrir otra). El efecto se va diluyendo con los días y
vuelve con cada despliegue que toque esos ficheros.

Arreglo en dos partes:

- **Servidor**: `Cache-Control: public, max-age=31536000, immutable` para
  `/assets/` (ver DEPLOY.md, «Caché del navegador»). Es seguro porque AssetMapper
  pone el hash del contenido en cada nombre.
- **Código**: `general.css`, `form.css` y los cuatro `js/` propios pasan de
  `public/` a `assets/css/` y `assets/js/`, para que también lleven hash y
  entren en esa regla. La ruta lógica es la misma (`css/general.css`,
  `js/color_mode.js`…), así que las plantillas no cambian: `asset()` resuelve
  solo a `/assets/css/general-<hash>.css`. **Desde ahora, tocar `general.css`
  exige `asset-map:compile`** al desplegar; sin él, la web sale sin estilos.

Los JS siguen siendo scripts clásicos (`<script src>`, sin `type="module"`), y
el orden de carga del `<head>` no cambia. `public/css/pagerfanta.css` se queda
donde estaba: ninguna plantilla lo usa.

### La sesión de 1 h (v1.5.6) necesita también el `php.ini` en Ubuntu

La nota de la v1.5.6 da por hecho que las sesiones caducadas las borra el GC de
PHP. En Ubuntu no es así: el paquete deja `session.gc_probability = 0` y las
borra `phpsessionclean.timer` cada 30 min, leyendo `gc_maxlifetime` del
`php.ini` (y su `conf.d`), no del `ini_set` que hace Symfony al arrancar la
sesión. Con el valor por defecto (1440 s), la sesión sin «Recuérdame» moría a
los 24–54 min de inactividad, no a los 60. Se arregla con un
`conf.d/99-econome.ini` en el servidor (DEPLOY.md, «Duración de la sesión»). En el
código no cambia nada: `framework.session.gc_maxlifetime` se queda para que dev
y prod digan lo mismo.

### `CategoryUsage::usedAs()` sin deprecación en PHP 8.5

Con `$categoryId` null usaba null como clave de array, que PHP 8.5 depreca.
Ahora devuelve `''` antes de mirar el array (sin id no hay historial).

---

## v1.5.7 — Filtro de fechas en Movimientos y recuperación de contraseña

### Movimientos abre el mes en curso

`TransactionController::index` aplica del día 1 al último del mes **solo si la
query no trae ningún parámetro de filtro** (`FILTER_PARAMS`). Basta uno, aunque
venga vacío, para respetarlo. Por eso los enlaces que quieren «todo» llevan
`date_from=` vacío: los dos «Limpiar», la etiqueta de fecha del móvil al
quitarla y el contador «Movimientos» de la tarjeta de cuenta. El drill-down de
categoría (`?category=X`) y el del dashboard ya traen filtro y no se recortan.
`/transaction/count` no aplica el defecto: el panel le manda siempre las fechas.

### Rango de fechas: `date_range_controller.js`

Los filtros de escritorio (un `<script>` suelto en `transaction/index`) y los
del panel móvil (`tx-filters`) montaban cada uno su flatpickr de rango con la
misma lógica copiada. Ahora los dos usan `date-range`, que además pone los
atajos («Este mes», «Mes anterior», «Últimos 3 meses», «Año actual») y
«Limpiar» dentro del calendario. flatpickr no trae nada de esto: se construye en
`onReady` sobre `calendarContainer`.

- `layout: side` (escritorio): mueve los nodos de flatpickr a `.fp-main` y pone
  los atajos en un panel a la izquierda.
- `layout: bottom` (móvil): rejilla de 2 columnas bajo los días. Los botones que
  había encima del campo en el panel se quitan.

Dentro de un `.offcanvas`, el calendario cuelga del panel y se coloca a mano
(ver `#placeInSheet`). `tx-filters` lo maneja por outlet (`clear()` y `reload()`)
y recalcula el recuento con el evento `date-range:change`.

Reparto de flatpickr desde aquí: **fecha suelta** (formularios, modal de
movimiento) → `date_picker_controller.js`; **rango** (filtros) →
`date_range_controller.js`. Ninguno se inicializa desde un `<script>` inline.

### Restablecer contraseña con sesión iniciada

`SecurityController::resetPassword` ya no redirige al inicio si hay sesión: el
token del enlace es la prueba de identidad, no la sesión. Tres casos:

- **Sin sesión**: igual que antes. Al terminar, al login.
- **Sesión de la misma cuenta**: se cambia y se sigue dentro (redirige al perfil).
- **Sesión de otra cuenta**: `$security->logout(false)`, flash y se recarga el
  mismo enlace ya como anónimo. Así nunca se trabaja con una sesión de A sobre la
  cuenta de B.

**Por qué las demás sesiones se cierran solas.** `User` no implementa
`EquatableInterface`, así que en cada petición Symfony compara el hash de la
contraseña guardado en sesión con el de BD; si no coincide, desautentica. La
sesión desde la que se cambia sobrevive porque Doctrine comparte la instancia de
`User` (identity map) entre la sesión y `$token->getUser()`, y al final de la
petición se serializa ya con el hash nuevo. Si algún día se implementa
`EquatableInterface` o se cambia cómo se serializa el usuario, esto deja de ser
gratis: hay que revisarlo.

**«Recuérdame» tras el cambio** (`App\Security\RememberMeRenewer`). La firma de
la cookie incluye el hash, así que también caducaba la del propio dispositivo.
Si la petición trae `REMEMBERME`, se hace `Security::login()` con
`RememberMeBadge` activado para emitirla firmada con la contraseña nueva. Lo usan
el cambio desde el perfil y el reset con sesión.

**Enlace no válido** → `security/reset_password_invalid.html.twig` con motivo:
`invalid` (404), `used` o `expired` (410). Antes un token caducado lanzaba
`AccessDenied`, que para un anónimo acaba en el login sin mensaje. Ojo con el
orden: el token se marca usado y se hace `flush()` **antes** de
`UserService::changePassword()`, porque ese método borra los tokens de reset sin
usar y, si no, el enlace pasaría de «ya usado» a «no válido».

### Enlace de restablecer desde el perfil

`POST /perfil/password/enlace` (`app_profile_password_reset_link`), con CSRF
`account_password_reset_link`. Es un POST a propósito: con un GET, el prefetch
del navegador o un `<img>` en otra web dispararían emails. El `<form>` está fuera
del de cambiar contraseña (no se pueden anidar) y el botón lo envía con el
atributo `form="password-reset-link-form"`. Clase `.btn-inline-link` en
`general.css`: un `<button>` que se lee como enlace dentro de un texto.

**Límite compartido**: `UserService::requestPasswordReset()` consume
`limiter.reset_password_email` (1 por minuto, clave `user_<id>`) tanto desde el
perfil como desde «Recuperar contraseña». Devuelve `null` si envió o el
`DateTimeImmutable` del siguiente intento. El perfil lo enseña; el formulario
público lo ignora y responde lo mismo siempre.

### «Recuperar contraseña» no revela qué emails existen

Antes, un email inexistente daba flash `danger` y se quedaba en la página, y uno
existente daba `success` y redirigía al login. Ahora los dos casos (y el de
límite superado) dan el mismo flash y la misma redirección. Queda una diferencia
de tiempo de respuesta (el envío del email es síncrono); pasarlo a Messenger la
quitaría.

### Tokens hasheados en BD

`user_token.token` guarda `sha256` del token del enlace (`UserToken::hash()`).
El token en claro solo existe en memoria al crearlo: `getPlainToken()` para el
email y lanza `LogicException` en un token cargado de BD. `getToken()` devuelve
el hash. Toda búsqueda por token tiene que pasar por `UserToken::hash()`
(`confirmEmail`, `resetPassword`, `UserTokenRepository::findValidToken`). La
migración `Version20261105120000` hashea los existentes para no romper enlaces ya
enviados. Su `down()` no hace nada y solo avisa: no hay esquema que deshacer y
un hash no se puede revertir, así que no bloquea bajar a migraciones anteriores.
Tras un rollback (con el código anterior), los enlaces pendientes dejan de valer.

Caducidad por tipo en `UserToken::LIFETIMES`: reset de contraseña 3 h, el resto
24 h. Además, `confirmEmail` ahora filtra por `TYPE_REGISTRATION`: antes
cualquier token (p. ej. uno de reset) confirmaba la cuenta.

---

## v1.5.6 — Eliminar en móvil, duración de sesión y límites de intentos

### Los modales de bulk-select salen de la tabla desktop

Borrar un movimiento desde las cards de móvil dejaba la página bloqueada con el
backdrop y sin modal: los forms y modales de `bulk-select` vivían en
`_table_desktop.html.twig`, que se incluye dentro de un `d-none d-md-block`, y un
modal con un padre oculto no se ve aunque Bootstrap lo abra. Ahora están en
`transaction/_table_modals.html.twig`, incluido en el wrapper del controller pero
fuera de los contenedores responsive (dashboard y Movimientos).

### Duración de la sesión

Sin «Recuérdame» la sesión dependía del `php.ini` (24 min de inactividad en
local, y en producción lo que tocase). Ahora `framework.session.gc_maxlifetime`
la fija en 60 min; `session: true` pasa a ser un bloque, pero el resto de
opciones sigue con sus valores por defecto. Es un mínimo, no un corte exacto: la
sesión caducada se borra cuando salta el GC de PHP (`gc_probability` /
`gc_divisor` del `php.ini`), así que puede durar algo más.

Con «Recuérdame» la cookie pasa de 7 a 21 días (`remember_me.lifetime: 1814400`).

### Más margen en los límites de intentos

El login (`login_throttling.max_attempts`) y el cambio de contraseña
(`rate_limiter.change_password.limit`) pasan de 5 a 7 intentos por cada 3 minutos.

---

## v1.5.5 — Mejora UX al crear movimientos

### Un solo botón de guardar, encadenar es un interruptor

Hubo dos botones, «Guardar» y «Guardar y añadir otro», con el segundo como
primario. Se unificaron en un único «Guardar ↵» y un interruptor «Seguir
añadiendo» al lado que decide si el modal se queda abierto o se cierra. Lo normal
es meter un movimiento y salir, así que el interruptor viene apagado en cada
apertura (también al duplicar) y dentro de una tanda se queda como esté.

El interruptor no lleva `name`: no viaja en el envío, solo lo lee el controlador.
Sin JS no hace nada y el formulario se envía como siempre.

Accesibilidad y teclado:

- Enter sobre el interruptor lo conmuta en vez de guardar (patrón *switch* de
  ARIA: Espacio y Enter). Quien va solo con teclado y pulsa Enter ahí quiere
  encenderlo, no guardar y cerrar el modal.
- Lleva una descripción oculta (`aria-describedby`) para lectores de pantalla.
  En PC, además, un tooltip con el mismo texto (sale de ese mismo nodo, target
  `chainHint`), por hover y por foco, con 400 ms de retraso para que no salte al
  cruzar el ratón hacia «Guardar».
- El tooltip no usa `data-bs-toggle` (tooltips.js los crea en todos lados): lo
  crea el controlador solo si `(hover: hover) and (pointer: fine)`. En táctil el
  primer toque abriría el tooltip en vez de conmutar.

### Franja de la tanda: nombre, importe y «Terminar»

La franja quedó en `✓ Alcampo −15,00 € ··· 2 en esta tanda [Terminar]`: fuera
«Registrado», la fecha y el punto de categoría. Es un acuse de recibo, basta con
reconocer el movimiento. El signo es el menos tipográfico (−), como en el
selector de tipo, y la moneda sale de la cuenta. `_added_item.html.twig` ya no
recibe `updated`.

«Terminar» (`btn-outline-success`) cierra el modal con `data-bs-dismiss`; la
recarga de detrás la sigue haciendo `hidden.bs.modal`. Con el interruptor
encendido el modal no se cierra solo, y la X no comunica «ya he acabado».

Se descartó rellenar el botón cuando el formulario está vacío: en una tanda de
N, «Terminar» solo es lo probable tras el último guardado, y el botón
parpadearía en cada alta compitiendo con el pulso de la franja.

La región `aria-live` envuelve solo el texto de la franja, no el botón: si no,
el lector anunciaría «Terminar» en cada alta.

### Sugerencias de nombre propias en vez del autocompletado del navegador

El autocompletado nativo no se puede limitar y repetía cada variante de
mayúsculas («alcampo», «Alcampo», «ALCAMPO»). Ahora el nombre va con
`autocomplete="off"` y, al crear, un `<datalist>` que rellena
`name_suggest_controller.js` desde `GET /transaction/suggest-names`:

- como mucho 2 nombres de la cuenta que empiezan por lo escrito (mínimo 2
  caracteres), los más usados primero y, a igualdad, los más recientes;
- agrupados por la collation de MySQL (insensible a mayúsculas y acentos), igual
  que la sugerencia de categoría; la grafía que sale la elige MySQL;
- sin el nombre ya escrito entero, y con `%`/`_` escapados en el `LIKE`;
- debounce de 200 ms (más corto que los 350 de categoría: tiene que llegar
  mientras se escribe) y `AbortController` para que una respuesta lenta no pise
  a la siguiente.

Sale del historial de la cuenta, no del navegador, así que es igual en cualquier
dispositivo. El desplegable lo sigue pintando el navegador: su aspecto no se
controla. Editando no hay sugerencias.

Importe y descripción también van sin autocompletado: el importe cambia casi
siempre y la descripción es texto libre. El del importe está en
`partials/_amount_type.html.twig`, así que aplica también a recurrentes.

---

## v1.4.0 — Registrar y editar movimientos, mucho más rápido

Esta versión junta dos trabajos que salieron seguidos: exprimir el flujo de meter
movimientos, y aligerar lo que descarga cada página.

Registrar un extracto entero eran N ciclos de abrir modal → rellenar → guardar → **redirect** → reabrir. El coste no estaba en teclear, sino en la ceremonia entre movimiento y movimiento. Este es el "Nivel 0" de `claude/bulk-transaction-entry.md`: exprimir el flujo actual sin tocar el modelo de datos ni meter todavía un importador.

En paralelo, antes casi todo el JS se descargaba en todas las páginas. Ahora cada
página carga solo lo suyo — lo que además hizo posible el resto: sin controllers
bajo demanda, cada pantalla se habría llevado el peso del modal.

### Alta encadenada (`tx_quick_add_controller.js`)

El modal ya no se cierra al guardar. `TransactionController::edit()` detecta XHR en el alta y responde JSON en vez de redirigir:

- válido → `200 {ok: true, item}` con la confirmación ya renderizada para la franja de la tanda;
- inválido → `422 {ok: false, body}` con **solo el cuerpo** del formulario re-renderizado.

Que vuelva solo el cuerpo y no el `<form>` entero es deliberado: el `_token` vive en el `form_start`/`form_end` del modal, así sobrevive al re-render y el siguiente envío sigue siendo válido.

El envío sin JS no cambia: sigue redirigiendo con su flash, y es lo que usa el formulario de página completa.

Al cerrar el modal habiendo añadido algo se recarga la página **una vez**, en lugar de una por movimiento, para que listado y KPIs de detrás no queden obsoletos.

**El acuse de recibo es una franja de una línea que se repinta, no una lista que crece.** La primera versión apilaba cada alta; con 5 movimientos el modal ya no cabía en pantalla. Ahora la altura es constante y el contador («N en esta tanda») cubre lo que aportaba la lista. Lo que hace visible el guardado es el pulso `.tx-added-pulse`, no el texto, que cambia poco entre un alta y la siguiente. Dentro de la franja solo se recorta el nombre: con conceptos de banco largos, el importe es justo lo que no puede desaparecer.

> Es de los pocos controllers **eager**: intercepta un envío.

### Editar también en el modal

Crear abría un modal, editar mandaba a otra pantalla. Mismo formulario, dos
experiencias distintas. Ahora las dos van por el modal.

`TransactionController::edit()` pasa a servir dos clientes según la petición sea
XHR o no. En XHR responde JSON: un `GET` devuelve el cuerpo del formulario más lo
que el modal necesita para reetiquetarse (`action`, `account`), y el `POST` la
confirmación. En navegación normal sigue renderizando `transaction/edit.html.twig`.

Solo se sustituye el **cuerpo**, nunca el `<form>`. El `_token` vive en el
`form_start`/`form_end` del modal y sobrevive al cambio de modo, porque el id del
token es el nombre del formulario (`transaction`) y es el mismo creando y editando.

Editando se ocultan el interruptor de encadenar y el enlace a recurrentes: son
piezas de "meter una tanda", y editar es una acción única.

### Los atajos se anuncian en su propio botón

Había una línea de pistas al pie del modal («Enter guarda y sigue · N abre esta
ventana»). Se cambió por un distintivo `.btn-kbd` dentro del botón que dispara
cada atajo: `↵` en «Guardar», `N` en los dos «Nuevo movimiento».

Sale gratis en mantenimiento: el `↵` vive dentro del botón, así que siempre dice
la verdad sin código extra —antes había que acordarse de ocultar la pista aparte,
y de hecho el controlador tenía un target `hint` solo para eso—. Editando solo
cambia la etiqueta (target `saveLabel`), no el botón entero, para no perder el
distintivo.

El `N` se oculta por debajo de `md` (`d-none d-md-inline-flex`): sin teclado
físico el aviso engaña. Los botones llevan `aria-keyshortcuts` y el distintivo va
`aria-hidden`, que es la forma correcta de anunciar un atajo a un lector de
pantalla sin que lea el adorno.

### El modal abre primero y carga después

Esperar al `fetch` para abrir dejaba ~1 s de nada tras el clic, que se lee como
que la aplicación se ha colgado. Ahora se abre al instante con un hueco de carga
(`.tx-form-loading`, con la altura aproximada del formulario para que no dé un
salto) y el cuerpo se inyecta al llegar. Mismo patrón que `tx_summary_controller.js`.

Abrir antes de tener los datos introduce tres carreras, y las tres están cerradas:

- **Enviar mientras carga.** El cuerpo aún es un spinner, así que un envío mandaría
  un movimiento vacío. `#loading` corta el envío.
- **Enviar al sitio equivocado.** La `action` se fija **antes** del `fetch`: la URL
  del enlace es la misma a la que hay que enviar, así que el formulario nunca
  apunta a crear mientras se edita.
- **Respuesta tardía.** Si cierras y reabres para crear, la respuesta en vuelo
  pisaría el formulario de alta. Cada apertura lleva número (`#loadSeq`) y las
  respuestas obsoletas se descartan.

### El controlador se mudó del `<form>` al `.modal-content`

`tx-quick-add` gobierna también el título y el nombre de cuenta de la cabecera, que
están **fuera** del formulario. Montado en el `<form>` esos targets no existían.
Ahora cuelga del `.modal-content` y el formulario es su target `form`; los
`data-action` siguen en el `<form>` porque Stimulus los resuelve contra el ancestro.

*`category-suggest` se queda en el `<form>`: todos sus targets están dentro.*

### La vista de página completa queda en desuso, no borrada

Nada enlaza ya a `transaction/edit.html.twig`, pero sigue viva: cubre las URLs
guardadas, el uso sin JavaScript y el fallback si el AJAX falla —los «Editar» son
`<a href>` de verdad y el modal solo los intercepta—. Está marcada como tal en la
plantilla y en el docblock del controlador. **Al tocar el formulario hay que mirar
las dos ramas.**

*Los movimientos recurrentes mantienen su flujo de página completa.*

### Flatpickr, de `<script>` suelto a controller

`_form_transaction.html.twig` inicializaba flatpickr con un `<script>` inline. Eso corre una vez y no ve el HTML inyectado —el problema que ya avisaba la nota permanente de abajo—, así que tras un error de validación el calendario quedaba muerto. Ahora es `date_picker_controller.js`, montado sobre el input, y Stimulus lo reconecta solo.

Expone `setDate()` porque con `altInput` escribir en el input original no repinta lo que el usuario ve; quien quiera cambiar la fecha desde fuera tiene que pasar por el controller.

> **Desde v1.9.0 ya no.** Solo lo usaba «Duplicar»; al quitarlo se fueron `setDate()`, `getDate()` y `visibleElement`. Si algún día hay que fijar la fecha desde fuera, vuelve a hacer falta pasar por `this.#picker.setDate()`.

*El formulario de recurrentes sigue con su `<script>` inline: allí no hay re-render por AJAX y su init está acoplado a la previsualización de frecuencia.*

### Fecha pegajosa

`TransactionDraftFactory` construye el borrador aplicando la última fecha usada en esa cuenta, guardada en sesión (`tx.last_date.<accountId>`). Existe como servicio porque el borrador se construye en tres sitios: listado, dashboard y formulario de página completa.

El alcance es la sesión a propósito: es un apaño para la tanda que estás metiendo, no una preferencia. Mañana lo correcto vuelve a ser hoy.

### Duplicar

> **Desde v1.9.0 ya no existe.** «Duplicar» se quitó del todo (ver v1.9.0). Lo de abajo queda como historia.

Los disparadores llevan los datos en `data-tx-*` (macro `partials/macros/_tx_duplicate.html.twig`) y `tx-quick-add` los escucha **por delegación en `document`**, no con `data-action`: viven fuera del controller (tabla, tarjetas de móvil) e incluso en HTML inyectado después (el modal de resumen), donde Stimulus no tendría a quién enganchar.

El importe va con coma decimal y sin separador de miles: es lo que espera el `MoneyType` con locale `es` y lo único que acepta el `pattern` del campo.

**Duplicar copia; no sugiere.** Ningún campo despacha eventos al rellenarse.
`category-suggest` escucha `input` en el nombre **y `change` en el tipo**, y en
cuanto se entera pisa 350 ms después la categoría copiada. La primera versión
esquivaba el `input` pero se dejaba el `change`, y el resultado era un fallo
silencioso: duplicabas un movimiento y su categoría cambiaba sola al segundo. Por
eso el tipo se fija con `#setType()`, que le habla a `amount-type` directamente en
vez de despachar un evento que escuchan los dos.

**La fecha se copia como todo lo demás.** La primera versión la dejaba en la pegajosa de sesión, con el argumento de que duplicar sirve para registrar una ocurrencia nueva. Se descartó al probarlo: hacía que el resultado dependiera de un estado invisible —el mismo clic sobre la misma fila daba un formulario distinto según lo que hubieras hecho antes—. Copiándola, duplicar es función de la fila que ves. El campo se resalta con `cat-autofill-flash` para que la fecha copiada no pase inadvertida al guardar.

### Acciones en bloque: categorizar

`#bulkForm` pasa a servir para las dos acciones; `bulk_select_controller.js` reescribe `action` y `_token` antes de enviar (cada ruta tiene su propio token). Así no hay dos juegos de checkboxes que mantener sincronizados.

Las categorías están tipadas, así que una selección mixta no puede recibir todas la misma: los movimientos cuyo tipo no casa **se omiten y se cuentan** en el flash. Colarlas descuadraría los gráficos; omitirlas en silencio sería mentir.

> **Desde v1.5.2 ya no aplica.** Las categorías dejaron de tener tipo: el tipo es del movimiento y una misma categoría vale para gastos e ingresos, así que categorizar en bloque ya no omite nada. Donde hace falta saber con qué tipos se usa una categoría (agrupar el desplegable, ocultar opciones en los filtros) se deduce del historial con `CategoryUsage`.

### El modal de alta, también en Movimientos

Era la página donde uno se sienta a meter un extracto y era la única que mandaba al formulario de página completa. Salió casi gratis porque el dashboard y el listado ya compartían los mismos partials.

### Stimulus: controllers bajo demanda

`assets/stimulus_bootstrap.js` importaba y registraba los controllers a mano, lo que los hacía *eager*: se descargaban siempre, apareciera o no su `data-controller`. El registro manual sobraba — StimulusBundle ya descubre solo todo `assets/controllers/*_controller.js` y deriva el nombre del fichero (`amount_type_controller.js` → `amount-type`). El bootstrap se ha quedado en una línea.

Con el auto-registro, cada controller puede pedir que solo se descargue cuando su elemento aparece en el DOM:

```js
/* stimulusFetch: 'lazy' */
export default class extends Controller {
```

**Al añadir un controller nuevo: `lazy` por defecto.** Déjalo eager solo si intercepta un envío o bloquea una acción destructiva (`confirm`, `confirm-match`, `friendship`); ahí llegar tarde significaría dejar pasar el submit sin su comprobación.

En la home se pasó de descargar 12 controllers a 3.

### Librerías de terceros por página

`chart.js` y `flatpickr` se cargaban desde `base.html.twig` —o sea, en todas las páginas— y sin `defer`. Los usan 5. Ahora viven en `templates/partials/assets/` y cada página declara lo que necesita:

```twig
{% block page_assets %}
    {% include 'partials/assets/_flatpickr.html.twig' %}
{% endblock %}
```

> ⚠️ El bloque `page_assets` está **en medio del CSS** de `base.html.twig`, no al final del `<head>`, y no conviene moverlo: `general.css` retematiza flatpickr para el modo claro/oscuro (tiene que cargar después), y esos `<script>` van sin `defer` porque las plantillas los invocan desde el body.

### Otros

- `color_mode.js` iba con `defer`, así que el tema se aplicaba después del primer pintado y se colaba un fogonazo en claro al navegar con tema oscuro. Ahora va sin `defer` y por delante del resto de scripts.
- Eliminada `templates/partials/macros/_grafico.html.twig`: macro huérfana y comentada entera.

---

## Notas permanentes

**Turbo está desactivado a propósito** (`assets/controllers.json`). El refresco parcial se hace a mano con `fetch` + Stimulus; ver `friendship_controller.js` (patrón `{html, sections}`) y `tx_summary_controller.js`. Stimulus reconecta solo los `data-controller` del HTML inyectado, pero los scripts sueltos de `assets/js/` (antes `public/js/`) no: corren una vez y no ven ese HTML nuevo.
