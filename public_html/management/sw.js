/* Vortexis Management: cache próprio e versionado, somente com a página pública de desconexão. */
const PREFIX = 'vortexis-management-offline-';
const CACHE = PREFIX + 'v1';
const BASE = new URL('./', self.location.href);
const OFFLINE = new URL('offline.html', BASE).href;
const PUBLIC_FILES = ['offline.html', 'assets/offline.css', 'icons/clinic-192.png', 'icons/clinic-512.png', 'icons/apple-touch-icon.png'].map(path => new URL(path, BASE).href);
self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(PUBLIC_FILES)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
  // Remove apenas versões antigas deste produto. Caches de outros PWAs (ex.: Therapy) não são tocados.
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith(PREFIX) && key !== CACHE).map(key => caches.delete(key)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', event => {
  const request = event.request;
  const url = new URL(request.url);
  if (request.method !== 'GET' || url.origin !== BASE.origin) return;
  if (request.mode === 'navigate' && url.pathname.startsWith(BASE.pathname)) {
    event.respondWith(fetch(request).catch(async () => (await caches.open(CACHE)).match(OFFLINE)));
    return;
  }
  if (PUBLIC_FILES.includes(url.href)) {
    event.respondWith(caches.open(CACHE).then(async cache => (await cache.match(request)) || fetch(request)));
  }
  // API, exportações, relatórios e sessões: somente rede, nunca Cache Storage (sem dados privados offline).
});
