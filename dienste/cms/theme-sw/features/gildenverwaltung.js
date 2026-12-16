/*
 * Gildenverwaltung im wp-admin (features/gildenverwaltung.php): Rückfragen vor folgenreichen Befehlen und
 * „Wird im Spiel übernommen …“ – fragt beim Spielserver nach, bis der Befehl erledigt ist, und lädt dann neu.
 */
(function () {
  'use strict';
  document.addEventListener('submit', function (ev) {
    var f = ev.target.closest('form[data-gv-confirm]');
    if (f && !window.confirm(f.getAttribute('data-gv-confirm'))) ev.preventDefault();
  });

  var box = document.querySelector('[data-gv-befehl]');
  if (!box) return;
  var id = box.getAttribute('data-gv-befehl');
  var url = box.getAttribute('data-gv-rest') + id;
  var tries = 0;
  function done(ok, text) {
    box.className = 'notice inline ' + (ok ? 'notice-success' : 'notice-error');
    box.querySelector('p').textContent = (ok ? '✓ ' : '✗ ') + text;
    var u = new URL(location.href);
    u.searchParams.delete('gv_befehl');
    history.replaceState(null, '', u.toString());
    if (ok) setTimeout(function () { location.reload(); }, 1200);
  }
  function ask() {
    tries++;
    fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': (window.SW_GV || {}).nonce || '' } })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.status === 'erledigt') return done(true, j.ergebnis);
        if (j.status === 'fehler') return done(false, j.ergebnis);
        if (tries > 40) {
          box.querySelector('p').textContent = 'Der Spielserver hat den Befehl noch nicht übernommen – läuft er gerade? Er wird erledigt, sobald er wieder da ist.';
          return;
        }
        setTimeout(ask, 1500);
      })
      .catch(function () { if (tries < 40) setTimeout(ask, 3000); });
  }
  setTimeout(ask, 1200);
})();
