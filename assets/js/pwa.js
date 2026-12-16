// Registra el service worker de la PWA (public/sw.js). Ver README.dev.md, v1.8.0.
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js')
            .catch((error) => console.warn('No se pudo registrar el service worker:', error));
    });
}
