/* Brief an einen Bot: Namensvorschläge (nur Bots) und Zeichenzähler */
(function () {
  var inp = document.getElementById('sw-bp-bot');
  var list = document.getElementById('sw-bp-bots');
  if (inp && list && inp.dataset.rest) {
    var timer = null, last = '';
    inp.addEventListener('input', function () {
      clearTimeout(timer);
      var q = inp.value.trim();
      if (q.length < 2 || q === last || !/^[\p{L}]+$/u.test(q)) return;
      timer = setTimeout(function () {
        last = q;
        fetch(inp.dataset.rest + (inp.dataset.rest.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q), {
          credentials: 'same-origin', headers: { 'X-WP-Nonce': inp.dataset.nonce || '' }
        }).then(function (r) { return r.ok ? r.json() : []; }).then(function (rows) {
          list.innerHTML = '';
          (Array.isArray(rows) ? rows : []).forEach(function (b) {
            var o = document.createElement('option');
            o.value = b.name;
            o.label = b.name + ' – ' + b.info;
            o.textContent = b.info;
            list.appendChild(o);
          });
        }).catch(function () {});
      }, 250);
    });
  }
  var ta = document.getElementById('sw-bp-text'), cnt = document.getElementById('sw-bp-count');
  if (ta && cnt) {
    var upd = function () { cnt.textContent = ta.value.length + ' / ' + ta.maxLength; };
    ta.addEventListener('input', upd);
    upd();
  }
})();
