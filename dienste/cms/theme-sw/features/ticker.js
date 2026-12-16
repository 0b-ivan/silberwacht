/* Silberwacht – Live-Ticker (features/ticker.php): eine Laufzeile ganz oben; alle 60 s neu laden (Einträge inkl. Stadtwache, Alarm vorne), Tempo an die Länge anpassen. */
(function () {
  'use strict';
  var box = document.getElementById('sw-tk');
  if (!box) return;
  var src = box.getAttribute('data-src');
  var alarm = box.querySelector('.sw-tk-fix'); // laufende Belagerung (rot, steht vorne fest)
  var lists = box.querySelectorAll('.sw-tk-list');
  var roll = box.querySelector('.sw-tk-roll');
  var reduced = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)');

  function speed() {
    if (!roll || !lists[0]) return;
    var w = lists[0].scrollWidth || 1200;
    roll.style.setProperty('--sw-tk-dur', Math.max(25, Math.round(w / 55)) + 's'); // ~55 px pro Sekunde
  }
  function poll() {
    if (document.hidden || !src) return;
    fetch(src, { cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
      return r.ok ? r.json() : null;
    }).then(function (j) {
      if (!j || !j.ok) return;
      if (alarm && typeof j.alarm === 'string' && alarm.innerHTML !== j.alarm) alarm.innerHTML = j.alarm;
      if (typeof j.items === 'string') {
        for (var i = 0; i < lists.length; i++) if (lists[i].innerHTML !== j.items) lists[i].innerHTML = j.items;
        speed();
      }
    }).catch(function () {});
  }
  speed();
  window.addEventListener('resize', speed);
  if (reduced && reduced.addEventListener) reduced.addEventListener('change', speed);
  setInterval(poll, 60000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
