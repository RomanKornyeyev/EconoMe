/*
 * Service worker de la PWA. Ver README.dev.md, v1.8.0.
 *
 * Solo hace una cosa: si una página no carga por falta de conexión, enseña
 * offline.html. No guarda páginas (son datos personales y de sesión: nunca se
 * debe ver un saldo viejo ni quedar nada en el móvil tras cerrar sesión) ni
 * /assets/ (el navegador ya los cachea un año, con hash en el nombre).
 *
 * Al cambiar este fichero u offline.html, sube VERSION: así se instala el
 * nuevo y se borra la caché anterior.
 */
const VERSION = 'v2';
const CACHE = `econome-${VERSION}`;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [OFFLINE_URL, '/icons/icon-192.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(
            keys.filter((key) => key.startsWith('econome-') && key !== CACHE)
                .map((key) => caches.delete(key))
        );
        // La petición de la página sale a la vez que arranca el service worker,
        // en vez de esperar a que arranque: sin esto, cada navegación pagaría
        // ese arranque.
        if (self.registration.navigationPreload) {
            await self.registration.navigationPreload.enable();
        }
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    // Solo navegaciones GET. CSS, JS, imágenes y fetch de Stimulus los gestiona
    // el navegador. Los formularios que navegan (login, altas sin modal…) son
    // navegaciones POST y tampoco pasan por aquí: si se cortara la red a medias,
    // el servidor podría haber guardado ya el envío, y offline.html (que
    // recarga sola al volver la red) lo reenviaría. Así, además, el service
    // worker nunca toca el cuerpo de un POST, contraseñas incluidas.
    if (event.request.mode !== 'navigate' || event.request.method !== 'GET') {
        return;
    }

    event.respondWith((async () => {
        try {
            const preloaded = await event.preloadResponse;
            return preloaded || await fetch(event.request);
        } catch {
            return (await caches.match(OFFLINE_URL)) || Response.error();
        }
    })());
});
