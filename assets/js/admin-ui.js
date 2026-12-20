/* FileReducer admin — shared helpers (no build step). */
(function () {
  'use strict';
  window.wp = window.wp || {};
  if (!wp.i18n) {
    wp.i18n = {
      __: function (text) { return text; },
      _n: function (single, plural, count) { return Number(count) === 1 ? single : plural; },
      sprintf: function (fmt) {
        var args = Array.prototype.slice.call(arguments, 1), i = 0;
        return String(fmt).replace(/%(\d+\$)?s/g, function () { return args[i++]; });
      }
    };
  }
  var __ = wp.i18n.__;
  var sprintf = wp.i18n.sprintf;
  var FR = (window.FileReducer = window.FileReducer || {});

  FR.esc = function (v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  FR.fmt = function (b) {
    b = Math.max(0, +b || 0);
    if (b < 1024) return Math.round(b) + ' B';
    if (b < 1048576) return (b < 10240 ? (b / 1024).toFixed(1) : String(Math.round(b / 1024))) + ' KB';
    return (b / 1048576).toFixed(1) + ' MB';
  };
  FR.num = function (n) { return (+n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 }); };
  FR.pct = function (orig, opt) { return orig ? Math.round((1 - opt / orig) * 100) : 0; };
  FR.ext = function (name) { var m = /\.([a-z0-9]+)(\s|$)/i.exec(String(name || '')); return m ? m[1].toLowerCase() : ''; };
  FR.extCls = function (e) { return 'fr-ext--' + (['jpg', 'jpeg', 'png', 'webp', 'gif'].indexOf(e) > -1 ? (e === 'jpeg' ? 'jpg' : e) : 'svg'); };
  FR.date = function (iso, long) {
    if (!iso) return '';
    var d = new Date(iso);
    if (isNaN(d)) return iso;
    return d.toLocaleDateString(undefined, long ? { year: 'numeric', month: 'long', day: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' });
  };
  FR.dateTime = function (iso) {
    if (!iso) return '';
    var d = new Date(iso);
    if (isNaN(d)) return iso;
    return d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
  };
  FR.ago = function (iso) {
    var d = new Date(iso), s = (Date.now() - d.getTime()) / 1000;
    if (isNaN(s)) return '';
    if (s < 60) return __( 'Just now', 'filereducer-image-optimizer' );
    if (s < 3600) return sprintf( __( '%s min ago', 'filereducer-image-optimizer' ), Math.floor(s / 60) );
    if (s < 86400) return sprintf( __( '%s h ago', 'filereducer-image-optimizer' ), Math.floor(s / 3600) );
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  };
  FR.sourceLabel = function (s) {
    return {
      manual: __( 'Manual', 'filereducer-image-optimizer' ),
      bulk: __( 'Bulk', 'filereducer-image-optimizer' ),
      auto: __( 'Auto (upload)', 'filereducer-image-optimizer' ),
      cli: __( 'WP-CLI', 'filereducer-image-optimizer' )
    }[s] || __( 'Manual', 'filereducer-image-optimizer' );
  };

  var CHECK = '<path d="m5 12.5 4.5 4.5L19 7.5"></path>';
  FR.icon = {
    check: function (size, color) { return '<svg width="' + (size || 14) + '" height="' + (size || 14) + '" viewBox="0 0 24 24" fill="none" stroke="' + (color || 'var(--fr-ok)') + '" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">' + CHECK + '</svg>'; },
    x: function (size, color) { return '<svg width="' + (size || 14) + '" height="' + (size || 14) + '" viewBox="0 0 24 24" fill="none" stroke="' + (color || 'currentColor') + '" stroke-width="2.6" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"></path></svg>'; },
    chev: '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"></path></svg>',
    bolt: '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8Z"></path></svg>',
    pause: '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="5" width="4" height="14" rx="1"></rect><rect x="14" y="5" width="4" height="14" rx="1"></rect></svg>',
    play: '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M7 5v14l12-7Z"></path></svg>',
    stop: '<svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2"></rect></svg>',
    rescan: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"></path><path d="M21 3v5h-5"></path></svg>',
    lock: '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><rect x="5" y="11" width="14" height="9" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path></svg>',
    key: '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="4.5"></circle><path d="m10.7 12.3 9.8-9.8M17 6l3 3M14.5 8.5l2 2"></path></svg>'
  };

  FR.privacyList = function (cls) {
    var items = [
      [__( 'Images you optimize', 'filereducer-image-optimizer' ), __( 'kept for your plan’s retention period, then deleted from FileReducer servers.', 'filereducer-image-optimizer' )],
      [__( 'Site URL and plugin version', 'filereducer-image-optimizer' ), __( 'to issue an API key and count credits.', 'filereducer-image-optimizer' )],
      [__( 'Nothing before you connect', 'filereducer-image-optimizer' ), __( 'no tracking, no admin email, no background calls.', 'filereducer-image-optimizer' )]
    ];
    return '<ul class="fr-checklist ' + (cls || '') + '">' + items.map(function (i) {
      return '<li>' + FR.icon.check() + '<span><strong>' + i[0] + '</strong> — ' + i[1] + '</span></li>';
    }).join('') + '</ul>';
  };

  FR.switchBtn = function (key, on, sm) {
    return '<button type="button" role="switch" aria-checked="' + (on ? 'true' : 'false') + '" class="fr-switch' + (sm ? ' fr-switch--sm' : '') + (on ? ' is-on' : '') + '" data-act="toggle" data-arg="' + key + '"></button>';
  };

  /* Plain permalinks put the route in ?rest_route=, so a second ? would miss the route and return the site HTML. */
  FR.restUrl = function (root, path) {
    var q = String(path || '').indexOf('?');
    var route = q === -1 ? String(path || '') : String(path).slice(0, q);
    var query = q === -1 ? '' : String(path).slice(q + 1);
    var url = String(root || '').replace(/\/?$/, '/') + route.replace(/^\//, '');
    if (query) url += (url.indexOf('?') === -1 ? '?' : '&') + query;
    return url;
  };

  function readJson(r) {
    return r.text().then(function (text) {
      var body = (text || '').replace(/^\uFEFF/, '').trim();
      var j = null;
      if (body && body.charAt(0) !== '<') {
        try { j = JSON.parse(body); } catch (e) { j = null; }
      }
      if (j && typeof j === 'object') {
        if (!r.ok) {
          var e = new Error(j.message || sprintf( __( 'Request failed (%s)', 'filereducer-image-optimizer' ), r.status ));
          e.code = j.code;
          e.status = r.status;
          throw e;
        }
        return j;
      }
      var msg = r.status === 401 || r.status === 403
        ? __( 'The admin session expired. Reload this page and try again.', 'filereducer-image-optimizer' )
        : (r.status === 502 || r.status === 504 || r.status === 524)
          ? __( 'The server stopped the request before it finished. Try again.', 'filereducer-image-optimizer' )
          : __( 'WordPress returned a page instead of data. Reload this page and try again.', 'filereducer-image-optimizer' );
      var err = new Error(msg);
      err.status = r.status;
      throw err;
    });
  }

  FR.api = function (path, opts) {
    opts = opts || {};
    var boot = window.FileReducerBoot;
    var headers = { 'X-WP-Nonce': boot.nonce, 'Accept': 'application/json' };
    if (opts.body) headers['Content-Type'] = 'application/json';
    return fetch(FR.restUrl(boot.root, path), {
      method: opts.method || 'GET',
      credentials: 'same-origin',
      headers: headers,
      body: opts.body ? JSON.stringify(opts.body) : undefined
    }).then(readJson);
  };
})();
