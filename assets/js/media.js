/* FileReducer — Optimize / Restore buttons in the Media Library (list + grid + edit screen). */
(function () {
  'use strict';
  var C = window.FileReducerMedia;
  if (!C) return;

  function restUrl(path) {
    var q = String(path).indexOf('?');
    var route = q === -1 ? path : path.slice(0, q);
    var query = q === -1 ? '' : path.slice(q + 1);
    var url = String(C.root || '').replace(/\/?$/, '/') + route.replace(/^\//, '');
    if (query) url += (url.indexOf('?') === -1 ? '?' : '&') + query;
    return url;
  }
  /* WordPress error pages put HTML in "message"; show only its text. */
  function plain(msg) {
    var s = String(msg || '');
    if (s.indexOf('<') === -1) return s;
    var d = document.createElement('div');
    d.innerHTML = s.replace(/<script[\s\S]*?<\/script>/gi, '');
    return (d.textContent || '').trim();
  }
  function call(path, method) {
    return fetch(restUrl(path), { method: method || 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Accept': 'application/json' } })
      .then(function (r) {
        return r.text().then(function (text) {
          var body = (text || '').replace(/^\uFEFF/, '').trim();
          var j = null;
          if (body && body.charAt(0) !== '<') {
            try { j = JSON.parse(body); } catch (e) { j = null; }
          }
          if (j && typeof j === 'object') {
            if (!r.ok) throw new Error(plain(j.message) || C.i18n.error);
            return j;
          }
          if (r.status === 401 || r.status === 403) throw new Error(C.i18n.session);
          if (r.status === 502 || r.status === 504 || r.status === 524) throw new Error(C.i18n.timeout);
          throw new Error(C.i18n.notJson);
        });
      });
  }
  function swap(cell, html) {
    var tmp = document.createElement('div');
    tmp.innerHTML = html;
    var n = tmp.firstElementChild;
    if (n) cell.replaceWith(n); // MutationObserver below picks it up
  }
  function busy(cell, label) {
    cell.innerHTML = '<span class="fr-mc-busy"><span class="fr-mc-spin"></span>' + label + '</span>';
  }
  /* Poll queued/processing cells (auto-optimize runs in the background). */
  function watch(cell, tries) {
    var st = cell.getAttribute('data-fr-status');
    if (st !== 'queued' && st !== 'processing') return;
    var n = tries || 0;
    setTimeout(function () {
      if (!document.body.contains(cell)) return;
      call('media/' + cell.getAttribute('data-fr-id'), 'GET').then(function (r) {
        swap(cell, r.html);
      }).catch(function (err) {
        if (n < 8) {
          watch(cell, n + 1);
          return;
        }
        cell.setAttribute('data-fr-status', 'failed');
        var span = document.createElement('span');
        span.className = 'fr-mc-err';
        span.textContent = err && err.message ? err.message : C.i18n.error;
        cell.innerHTML = '';
        cell.appendChild(span);
      });
    }, 4000);
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('.fr-media-cell [data-fr-action]');
    if (!b) return;
    e.preventDefault();
    var cell = b.closest('.fr-media-cell'), id = cell.getAttribute('data-fr-id'), act = b.getAttribute('data-fr-action');
    if (act === 'optimize' && !C.started) {
      if (window.confirm(C.i18n.start)) window.location.href = C.dashboard;
      return;
    }
    busy(cell, act === 'restore' ? C.i18n.restoring : C.i18n.optimizing);
    call((act === 'restore' ? 'restore/' : 'optimize/') + id).then(function (r) {
      swap(cell, r.html);
      if (r.result === 'no_credits' && window.confirm(r.message + '\n\n' + C.i18n.more)) window.location.href = C.dashboard + '&tab=account';
    }).catch(function (err) {
      call('media/' + id, 'GET').then(function (r) { swap(cell, r.html); });
      window.alert(err.message);
    });
  });

  function scan() { document.querySelectorAll('.fr-media-cell').forEach(watch); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
  /* Grid-mode attachment modal renders fields dynamically. */
  new MutationObserver(function (list) {
    list.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) (n.matches('.fr-media-cell') ? [n] : n.querySelectorAll('.fr-media-cell')).forEach(watch); }); });
  }).observe(document.body, { childList: true, subtree: true });
})();
