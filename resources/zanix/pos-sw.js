/* Zanix POS service worker (spec §6.4: offline mode).
   Only the till: its page (network first, the last copy when offline) and the
   static files it needs (the React build, CSS, JS, fonts). Everything else goes to the network
   untouched, so the rest of Zanix never shows stale pages. */
var CACHE = 'zanix-pos-v2';
var TILL = '/next/pos';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  // The earlier till's copies (the Filament page) are no longer used.
  e.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

function staticFile(url) {
  return /^\/(build|css|js|fonts)\//.test(url.pathname) || /^\/livewire\/.*\.js$/.test(url.pathname) || url.pathname === '/favicon.svg';
}

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') return;
  var url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  if (req.mode === 'navigate' && url.pathname === TILL) {
    e.respondWith(fetch(req).then(function (res) {
      if (res.ok && !res.redirected) { var copy = res.clone(); caches.open(CACHE).then(function (c) { c.put(TILL, copy); }); }
      return res;
    }).catch(function () { return caches.match(TILL); }));
    return;
  }

  // The till's old address redirects online; offline it opens the kept till.
  if (req.mode === 'navigate' && url.pathname === '/pos') {
    e.respondWith(fetch(req).catch(function () { return caches.match(TILL); }));
    return;
  }

  if (staticFile(url)) {
    e.respondWith(caches.open(CACHE).then(function (c) {
      return c.match(req).then(function (hit) {
        var fresh = fetch(req).then(function (res) { if (res.ok) c.put(req, res.clone()); return res; }).catch(function () { return hit; });
        return hit || fresh;
      });
    }));
  }
});
