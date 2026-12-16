/*
 * Silberwacht – Service Worker (ausgeliefert über /?sw_app=sw, Scope „/“).
 * Absichtlich minimal: Er legt NUR die Offline-Seite in den Cache. Seiten, Bilder, Skripte gehen immer ans Netz,
 * damit nie etwas Veraltetes angezeigt wird. Fällt das Netz aus, kommt bei Seitenaufrufen die Offline-Seite.
 * Außerdem: Klick auf eine Belagerungs-Benachrichtigung öffnet die Karte.
 */
'use strict';
var CACHE = 'silberwacht-offline-v1';
var OFFLINE = new URL('/?sw_app=offline', self.location.origin).href;

self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(CACHE)
    .then(function (c) { return c.add(new Request(OFFLINE, { cache: 'reload', credentials: 'same-origin' })); })
    .then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k.indexOf('silberwacht-') === 0 && k !== CACHE; })
      .map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.mode !== 'navigate' || req.method !== 'GET') return; // alles andere geht unverändert ans Netz
  var url = new URL(req.url);
  if (url.origin !== self.location.origin || /^\/wp-(admin|login)/.test(url.pathname)) return;
  e.respondWith(fetch(req).catch(function () {
    return caches.match(OFFLINE).then(function (r) { return r || Response.error(); });
  }));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var target = (e.notification.data && e.notification.data.url) || '/';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      var c = list[i];
      if (new URL(c.url).origin === self.location.origin && 'focus' in c) {
        return c.focus().then(function (w) { return w && w.navigate ? w.navigate(target) : null; }).catch(function () {});
      }
    }
    return self.clients.openWindow ? self.clients.openWindow(target) : null;
  }));
});
