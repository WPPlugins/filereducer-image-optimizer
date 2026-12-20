/* FileReducer admin — app state, header, events, polling. */
(function () {
  'use strict';
  var FR = window.FileReducer, esc = FR.esc, boot = window.FileReducerBoot;
  var __ = wp.i18n.__;
  var sprintf = wp.i18n.sprintf;
  var root = document.getElementById('filereducer-app');
  if (!root || !boot) return;

  var PAGES = ['dash', 'bulk', 'history', 'account', 'settings'];
  var S = (FR.S = {
    d: boot.state,
    page: PAGES.indexOf(boot.tab) > -1 ? boot.tab : 'dash',
    modal: null, connectMode: 'login', busy: {}, toast: '', confirm: false, upSel: null, keyVal: '', keyErr: '',
    hist: { filter: 'all', page: 1, pages: 1, rows: null, counts: null },
    diag: { st: 'idle', rows: [] },
    bulkLoaded: false
  });


  /* ---------- derived context ---------- */
  FR.ctx = function () {
    var d = S.d, u = d.usage || {}, started = d.type !== 'none';
    var pk = !started || d.type === 'guest' ? 'guest' : (u.plan || 'free');
    var packOnly = started && !!u.pack_only;
    var limit = +u.limit || 0, used = +u.used || 0, rem = Math.max(0, limit - used);
    // Same bands as the account app: orange at 10% left, red at 5% left.
    var ratio = limit > 0 ? rem / limit : 0;
    var out = started && limit > 0 && rem <= 0;
    var critical = started && limit > 0 && ratio <= 0.05;
    var warn = started && limit > 0 && ratio > 0.05 && ratio <= 0.1;
    var level = out ? 'out' : critical ? 'critical' : warn ? 'low' : 'ok';
    var isPack = pk === 'pack' || packOnly, base = { pack_pro: 'pro', pack_business: 'business', pack: null }[pk];
    if (base === undefined) base = pk;
    var renewDate = u.period_end ? FR.date(u.period_end) : '';
    var packUntil = u.purchased_expires ? FR.date(u.purchased_expires) : '';
    var resets = !packOnly && (pk === 'guest' || pk === 'free');
    var c = {
      started: started, connected: d.type === 'account', guest: d.type === 'guest', pk: pk, packOnly: packOnly,
      hasPack: started && !packOnly && !!u.has_pack,
      planName: packOnly ? __( 'Credits', 'filereducer-image-optimizer' ) : (u.plan_name || (pk === 'guest' ? __( 'Guest', 'filereducer-image-optimizer' ) : __( 'Free', 'filereducer-image-optimizer' ))),
      limit: limit, used: used, rem: rem, remLabel: FR.num(rem), limitLabel: FR.num(limit),
      leftPct: Math.max(0.6, ratio * 100).toFixed(1) + '%', level: level, low: warn, critical: critical && !out, out: out,
      barCls: critical ? 'is-danger' : warn ? 'is-warn' : '',
      darkBarCls: critical ? 'is-light-danger' : warn ? 'is-light-warn' : 'is-light',
      renewShort: isPack ? __( 'Credit pack', 'filereducer-image-optimizer' ) : renewDate ? sprintf( resets ? __( 'Resets %s', 'filereducer-image-optimizer' ) : __( 'Renews %s', 'filereducer-image-optimizer' ), FR.date(u.period_end).replace(/,? \d{4}$/, '') ) : '',
      renewLabel: isPack ? (packUntil ? sprintf( __( 'Until %s', 'filereducer-image-optimizer' ), packUntil ) : __( 'Credit pack', 'filereducer-image-optimizer' )) : renewDate ? sprintf( resets ? __( 'Resets %s', 'filereducer-image-optimizer' ) : __( 'Renews %s', 'filereducer-image-optimizer' ), renewDate ) : '',
      renewFull: isPack ? (packUntil ? sprintf( __( 'Credit pack · until %s', 'filereducer-image-optimizer' ), packUntil ) : __( 'Credit pack · no monthly plan', 'filereducer-image-optimizer' )) : (u.period_end ? FR.date(u.period_end, true) : '—'),
      renewOn: renewDate || __( 'the next period', 'filereducer-image-optimizer' ),
      bulkAllowed: true,
      apiAllowed: !u.features || u.features.api !== false,
      cycle: packOnly || pk === 'pack' ? __( 'One-time', 'filereducer-image-optimizer' ) : (u.billing_cycle === 'yearly' ? __( 'Yearly', 'filereducer-image-optimizer' ) : (pk === 'guest' ? '' : __( 'Monthly', 'filereducer-image-optimizer' ))),
      backupFeature: __( 'Included', 'filereducer-image-optimizer' ),
      maxFile: u.features && u.features.max_file_mb ? (u.features.max_file_mb >= 1024 ? sprintf( __( '%s GB', 'filereducer-image-optimizer' ), u.features.max_file_mb / 1024 ) : sprintf( __( '%s MB', 'filereducer-image-optimizer' ), u.features.max_file_mb )) : '—',
      buckets: u.buckets || [], stale: !!u.stale,
      badgeCls: { guest: 'fr-badge--neutral', free: 'fr-badge--neutral', pro: 'fr-badge--accent', business: 'fr-badge--dark', pack: 'fr-badge--neutral', pack_pro: 'fr-badge--accent', pack_business: 'fr-badge--dark' }[pk] || 'fr-badge--neutral'
    };
    var cat = d.catalog && d.catalog.plans && d.catalog.plans.length ? d.catalog : null;
    c.offers = cat ? cat.plans.filter(function (p) { return p.price > 0 && p.slug !== pk && p.slug !== base; }) : [];
    c.packs = cat && cat.packs ? cat.packs : [];
    c.creditMb = +(cat && cat.credit_mb) || 50;
    /* Plan numbers come from the catalog, so the text always matches the live plans. */
    c.perMonth = function (slug) {
      var plan = null;
      (cat ? cat.plans : []).forEach(function (p) { if (p.slug === slug) plan = p; });
      return plan && +plan.credits ? sprintf( __( '%s credits a month', 'filereducer-image-optimizer' ), FR.num(plan.credits) ) : __( 'more credits every month', 'filereducer-image-optimizer' );
    };
    var pricingLater = { secondaryLabel: __( 'Maybe later', 'filereducer-image-optimizer' ), secondary: 'closeModal' };
    c.up = Object.assign({}, pricingLater, ({
      guest: { title: out ? __( 'This old guest key has no credits left', 'filereducer-image-optimizer' ) : __( 'Connect your account', 'filereducer-image-optimizer' ), body: __( 'This site still has a guest key from an older version. The plugin does not create guest users. Connect your FileReducer account to keep optimizing.', 'filereducer-image-optimizer' ), short: __( 'Connect an account to replace this old guest key.', 'filereducer-image-optimizer' ), cta: __( 'Connect account', 'filereducer-image-optimizer' ), secondaryLabel: __( 'I have an account', 'filereducer-image-optimizer' ), secondary: 'openConnect' },
      free: { title: out ? __( 'You’ve used all your free credits this month', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: sprintf( __( 'Go Pro for %1$s. Not ready? Your free credits reset on %2$s.', 'filereducer-image-optimizer' ), c.perMonth('pro'), c.renewOn ), short: sprintf( __( 'Upgrade to Pro for %s.', 'filereducer-image-optimizer' ), c.perMonth('pro') ), cta: __( 'Upgrade to Pro', 'filereducer-image-optimizer' ) },
      pro: { title: out ? __( 'You’ve used all your Pro credits this month', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: sprintf( __( 'Move to Business for %s, or add a one-time credit pack.', 'filereducer-image-optimizer' ), c.perMonth('business') ), short: __( 'Upgrade to Business or add a credit pack.', 'filereducer-image-optimizer' ), cta: __( 'Upgrade to Business', 'filereducer-image-optimizer' ) },
      business: { title: out ? __( 'You’ve used all your Business credits', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: __( 'Add a one-time credit pack, or contact us for a custom plan.', 'filereducer-image-optimizer' ), short: __( 'Add a credit pack to continue.', 'filereducer-image-optimizer' ), cta: __( 'Buy credit pack', 'filereducer-image-optimizer' ) },
      pack: { title: out ? __( 'You’ve used your credit pack', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: sprintf( __( 'Buy another credit pack, or subscribe to Pro for %s.', 'filereducer-image-optimizer' ), c.perMonth('pro') ), short: __( 'Buy another pack or subscribe to Pro.', 'filereducer-image-optimizer' ), cta: __( 'Buy credit pack', 'filereducer-image-optimizer' ) },
      pack_pro: { title: out ? __( 'You’ve used all Pro and pack credits', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: sprintf( __( 'Move to Business for %s, or add another credit pack.', 'filereducer-image-optimizer' ), c.perMonth('business') ), short: __( 'Upgrade to Business or add a credit pack.', 'filereducer-image-optimizer' ), cta: __( 'Upgrade to Business', 'filereducer-image-optimizer' ) },
      pack_business: { title: out ? __( 'You’ve used all Business and pack credits', 'filereducer-image-optimizer' ) : __( 'Need more credits?', 'filereducer-image-optimizer' ), body: __( 'Add another credit pack, or contact us for a custom plan.', 'filereducer-image-optimizer' ), short: __( 'Add a credit pack to continue.', 'filereducer-image-optimizer' ), cta: __( 'Buy credit pack', 'filereducer-image-optimizer' ) }
    })[packOnly ? 'pack' : pk] || {});
    c.headerCta = !started ? { label: __( 'Connect', 'filereducer-image-optimizer' ), act: 'openConnect' } : pk === 'guest' ? { label: __( 'Connect account', 'filereducer-image-optimizer' ), act: 'openConnect' } : (pk === 'free' && !packOnly) ? { label: __( 'Upgrade', 'filereducer-image-optimizer' ), act: 'openUpgrade', arg: 'plan' } : { label: __( 'Buy credits', 'filereducer-image-optimizer' ), act: 'openUpgrade', arg: 'pack' };
    var offerIds = c.offers.map(function (p) { return 'plan:' + p.slug; });
    var packIds = c.packs.map(function (p) { return 'pack:' + p.id; });
    var known = offerIds.concat(packIds);
    var def = offerIds.length ? offerIds[0] : (packIds[0] || '');
    c.upSel = S.upSel && known.indexOf(S.upSel) > -1 ? S.upSel : def;
    return c;
  };

  /* ---------- header + shell ---------- */
  function header(c) {
    var d = S.d;
    var tabs = [['dash', __( 'Dashboard', 'filereducer-image-optimizer' )], ['bulk', __( 'Bulk Optimize', 'filereducer-image-optimizer' )], ['history', __( 'History', 'filereducer-image-optimizer' )], ['account', __( 'Account', 'filereducer-image-optimizer' )], ['settings', __( 'Settings', 'filereducer-image-optimizer' )]];
    var status = c.started ? sprintf( __( 'Optimizing images for %s', 'filereducer-image-optimizer' ), esc(d.site) ) : sprintf( __( 'Not started for %s', 'filereducer-image-optimizer' ), esc(d.site) );
    var badge = c.started ? '<span class="fr-badge ' + c.badgeCls + '">' + esc(c.planName) + (c.hasPack ? ' + ' + __( 'Credits', 'filereducer-image-optimizer' ) : '') + '</span>' : '';
    var cta = '<button type="button" class="fr-btn fr-btn--dark fr-btn--sm" data-act="' + c.headerCta.act + '"' + (c.headerCta.arg ? ' data-arg="' + c.headerCta.arg + '"' : '') + '>' + c.headerCta.label + '</button>';
    var credit = c.started
      ? '<div class="fr-credit-chip"><button type="button" class="fr-credit-meter" data-act="go" data-arg="account">' +
        '<span class="fr-credit-meter-top"><span><span class="fr-credit-left fr-num">' + c.remLabel + '</span> <span class="fr-credit-of fr-num">/ ' + c.limitLabel + '</span></span><span class="fr-credit-renew">' + esc(c.renewShort) + '</span></span>' +
        '<span class="fr-progress fr-progress--thin"><span class="' + c.barCls + '" style="width:' + c.leftPct + '"></span></span></button>' + cta + '</div>'
      : cta;
    return '<header class="fr-header"><div class="fr-container"><div class="fr-header-top">' +
      '<div class="fr-brand"><img class="fr-brand-logo" src="' + esc(boot.logo) + '" alt="FileReducer"><div class="fr-stack-sm">' +
      '<div class="fr-row"><span class="fr-brand-title">FileReducer</span>' + badge + '</div>' +
      '<span class="fr-site-status"><span class="fr-dot ' + (c.started && !d.revoked ? 'fr-dot--ok' : 'fr-dot--muted') + '"></span>' + status + '</span></div></div>' +
      credit +
      '</div><nav class="fr-tabs">' + tabs.map(function (t) {
        return '<button type="button" class="fr-tab' + (S.page === t[0] ? ' is-active' : '') + '" data-act="go" data-arg="' + t[0] + '">' + t[1] + '</button>';
      }).join('') + '</nav></div></header>';
  }

  function notices(c) {
    var h = '';
    if (S.d.revoked) h += '<div class="fr-notice fr-notice--danger"><span>' + __( 'FileReducer could not authenticate this site. Reconnect to resume optimization.', 'filereducer-image-optimizer' ) + '</span><button type="button" class="fr-btn fr-btn--danger fr-btn--sm" data-act="openReconnect">' + __( 'Reconnect', 'filereducer-image-optimizer' ) + '</button></div>';
    var choices = c.pk === 'guest' ? '<button type="button" class="fr-btn fr-btn--primary fr-btn--sm" data-act="upPrimary">' + esc(c.up.cta) + '</button>' : FR.creditChoices();
    if (c.out) h += '<div class="fr-notice fr-notice--danger"><div class="fr-stack-sm"><strong>' + esc(c.up.title) + '</strong><span>' + sprintf( __( 'Optimization is paused — nothing was changed. %s', 'filereducer-image-optimizer' ), esc(c.up.short) ) + '</span></div>' + choices + '</div>';
    else if (c.critical) h += '<div class="fr-notice fr-notice--danger"><div class="fr-stack-sm"><strong>' + __( 'Credits are almost gone', 'filereducer-image-optimizer' ) + '</strong><span>' + __( '5% or less of your credits are left. They are about to run out.', 'filereducer-image-optimizer' ) + '</span></div>' + choices + '</div>';
    else if (c.low) h += '<div class="fr-notice fr-notice--warn"><div class="fr-stack-sm"><strong>' + __( 'Running low on credits', 'filereducer-image-optimizer' ) + '</strong><span>' + __( '10% or less of your credits are left. Upgrade your plan or buy a credit pack.', 'filereducer-image-optimizer' ) + '</span></div>' + choices + '</div>';
    return h;
  }

  var focusKey = null;
  function render() {
    var c = FR.ctx(), V = FR.views;
    var a = document.activeElement, sel = null;
    if (a && a.dataset && a.dataset.input && root.contains(a)) { focusKey = a.dataset.input; try { sel = [a.selectionStart, a.selectionEnd]; } catch (e) {} } else focusKey = null;
    var body = (V[S.page] || V.dash)(c);
    var ver = boot.version ? '<footer class="fr-foot">v' + esc(boot.version) + '</footer>' : '';
    root.innerHTML = header(c) + '<div class="fr-container fr-content">' + notices(c) + body + ver + '</div>' + (S.modal ? V.modal(c) : '') +
      (S.toast ? '<div class="fr-toast" role="status">' + FR.icon.check(15, '#34d399') + esc(S.toast) + '</div>' : '');
    settleRing();
    settleDots();
    if (focusKey) {
      var el = root.querySelector('[data-input="' + focusKey + '"]');
      if (el) { el.focus(); if (sel && el.setSelectionRange && el.type !== 'number') try { el.setSelectionRange(sel[0], sel[1]); } catch (e) {} }
    }
  }
  FR.render = render;

  function set(p) { Object.assign(S, p); render(); }
  var toastT;
  function toast(t) { clearTimeout(toastT); set({ toast: t }); toastT = setTimeout(function () { set({ toast: '' }); }, 3200); }
  FR.toast = toast;
  function fail(e) { toast(e && e.message ? e.message : __( 'Something went wrong.', 'filereducer-image-optimizer' )); }
  function apply(payload) { if (payload && payload.settings) { S.d = payload; } }
  function busy(k, v) { S.busy[k] = v; render(); }
  function openUrl(u) { var w = window.open(u, '_blank', 'noopener'); if (!w) window.location.href = u; }

  /* ---------- data loaders ---------- */
  var accountSync = 0, lastLive = 0;
  function refresh(force) {
    if (force) lastLive = Date.now();
    var sync = ++accountSync;
    return FR.api('state' + (force ? '?refresh=1' : '')).then(function (p) {
      if (sync !== accountSync) return;
      apply(p);
      render();
    }).catch(function () {});
  }
  function loadBulk() {
    S.bulkLoaded = false; render();
    var sync = accountSync;
    return FR.api('bulk').then(function (r) {
      S.d.bulk = r.bulk; S.d.stats = r.stats;
      if (r.usage && sync === accountSync) S.d.usage = r.usage;
      S.bulkLoaded = true; render(); schedule();
    }).catch(fail);
  }
  function loadHist() {
    return FR.api('history?status=' + encodeURIComponent(S.hist.filter) + '&page=' + (S.hist.page || 1)).then(function (r) {
      S.hist.rows = r.rows;
      S.hist.counts = r.counts;
      S.hist.page = r.page || 1;
      S.hist.pages = r.pages || 1;
      render();
    }).catch(fail);
  }
  function bulkAct(a) {
    if (S.busy.bulk) return;
    S.busy.bulk = a;
    render();
    var sync = accountSync;
    return FR.api('bulk/' + a, { method: 'POST' }).then(function (r) {
      S.busy.bulk = '';
      S.d.bulk = r.bulk; S.d.stats = r.stats;
      if (r.usage && sync === accountSync) S.d.usage = r.usage;
      render(); schedule();
      if (a === 'cancel') toast('Stopped. Images not yet processed were left untouched.');
    }).catch(function (e) { S.busy.bulk = ''; fail(e); });
  }

  /* Bulk runs while this page is open (one image per tick) and via WP-Cron when it isn't. */
  var pollT = null, ticking = false, pollGen = 0, stopping = false;
  var ringSpinAt = 0, RING_TURN_MS = 2600, dotT = null, NOW_TURN_MS = 1100, NOW_ARC_MS = 1600;
  function settleRing() {
    var spin = root.querySelector('.fr-ring.is-run .fr-ring-spin');
    if (!spin) { ringSpinAt = 0; return; }
    if (!ringSpinAt) ringSpinAt = Date.now();
    // The dashboard HTML is replaced on each refresh. A negative delay keeps the turn going.
    spin.style.animationDelay = (-((Date.now() - ringSpinAt) % RING_TURN_MS)) + 'ms';
  }
  /* Plain "." ".." "..." after the filename. The spinner keeps turning across re-renders. */
  function settleDots() {
    clearInterval(dotT);
    dotT = null;
    var nodes = root.querySelectorAll('.fr-now-dots');
    var spins = root.querySelectorAll('.fr-now-spin svg');
    var arcs = root.querySelectorAll('.fr-now-arc');
    var t = Date.now();
    for (var s = 0; s < spins.length; s++) spins[s].style.animationDelay = (-(t % NOW_TURN_MS)) + 'ms';
    for (var a = 0; a < arcs.length; a++) arcs[a].style.animationDelay = (-(t % NOW_ARC_MS)) + 'ms';
    if (!nodes.length) return;
    function paint() {
      var n = (Math.floor(Date.now() / 450) % 3) + 1;
      var text = n === 1 ? '.' : n === 2 ? '..' : '...';
      for (var i = 0; i < nodes.length; i++) nodes[i].textContent = text;
    }
    paint();
    dotT = setInterval(paint, 450);
  }
  function stopBulkPoll() {
    pollGen++;
    clearTimeout(pollT);
    ticking = false;
  }
  function schedule() {
    clearTimeout(pollT);
    var gen = pollGen;
    var connected = S.d.type && S.d.type !== 'none';
    var running = S.d.bulk && S.d.bulk.state === 'running';
    if (running && !connected) {
      if (stopping) return;
      stopping = true;
      FR.api('bulk/cancel', { method: 'POST' }).then(function (r) {
        stopping = false;
        if (gen !== pollGen) return;
        S.d.bulk = r.bulk; S.d.stats = r.stats;
        render(); schedule();
      }).catch(function () { stopping = false; });
      return;
    }
    pollT = setTimeout(function () {
      if (gen !== pollGen) return;
      if (document.hidden) return schedule();
      if (running && !ticking) {
        ticking = true;
        var sync = accountSync;
        var reqGen = pollGen;
        FR.api('bulk/tick', { method: 'POST' }).then(function (r) {
          if (reqGen !== pollGen || !S.d.type || S.d.type === 'none') return;
          var was = S.d.bulk.state; S.d.bulk = r.bulk; S.d.stats = r.stats;
          if (r.usage && sync === accountSync) S.d.usage = r.usage;
          if (was === 'running' && r.bulk.state !== 'running') refresh(true);
          else if (Date.now() - lastLive > 20000) refresh(true);
          render();
        }).catch(function () {}).then(function () { ticking = false; if (reqGen === pollGen) schedule(); });
      } else if (!running) {
        refresh(true).then(function () { if (gen === pollGen) schedule(); });
      } else schedule();
    }, running ? 900 : 20000);
  }

  /* Keeps updating already-compressed URLs until the batch queue is empty. */
  function finishSettings(p, prev) {
    apply(p);
    render();
    var left = p && p.serve_left ? p.serve_left : 0;
    if (!left || (prev && left >= prev)) return Promise.resolve(p);
    toast(__('Updating images…', 'filereducer-image-optimizer'));
    return FR.api('serve/tick', { method: 'POST' }).then(function (n) { return finishSettings(n, left); });
  }

  /* ---------- actions ---------- */
  var A = {
    go: function (p) { set({ page: p, confirm: false }); history.replaceState(null, '', boot.pageUrl + (p === 'dash' ? '' : '&tab=' + p)); if (p === 'bulk') loadBulk(); if (p === 'history') loadHist(); if (p === 'account') refresh(true); window.scrollTo(0, 0); },
    /* Every switch saves on its own, on the Dashboard and on Settings. */
    toggle: function (k) {
      var body = {}; body[k] = !S.d.settings[k];
      S.d.settings[k] = body[k]; render();
      FR.api('settings', { method: 'POST', body: body }).then(function (p) { return finishSettings(p); }).then(function () { toast(__( 'Saved.', 'filereducer-image-optimizer' )); }).catch(function (e) { S.d.settings[k] = !body[k]; render(); fail(e); });
    },
    preset: function (k) {
      var prev = S.d.settings.preset;
      if (prev === k) return;
      S.d.settings.preset = k; render();
      FR.api('settings', { method: 'POST', body: { preset: k } }).then(function (p) { apply(p); render(); toast(__( 'Saved.', 'filereducer-image-optimizer' )); }).catch(function (e) { S.d.settings.preset = prev; render(); fail(e); });
    },
    removeGuest: function () {
      if (S.busy.guest) return;
      stopBulkPoll();
      S.busy.guest = true; render();
      FR.api('guest', { method: 'DELETE' }).then(function (p) { S.busy.guest = false; apply(p); toast(__( 'Old guest key removed. Connect an account to optimize.', 'filereducer-image-optimizer' )); schedule(); }).catch(function (e) { S.busy.guest = false; fail(e); schedule(); });
    },
    dismissBanner: function () { S.d.banner_hidden = true; render(); FR.api('dismiss-banner', { method: 'POST' }).catch(function () {}); },
    openConnect: function () { set({ modal: 'connect', connectMode: 'login', reconnecting: false }); },
    openReconnect: function () { set({ modal: 'reconnect', connectMode: 'login', reconnecting: true }); },
    openSignup: function () { set({ modal: 'connect', connectMode: 'signup' }); },
    openKey: function () { set({ modal: 'key', keyVal: '', keyErr: '' }); },
    closeModal: function () { set({ modal: null }); },
    continueConnect: function () {
      busy('connect', true);
      var sel = FR.ctx().upSel;
      FR.api('connect', { method: 'POST', body: { mode: S.connectMode, plan: S.connectMode === 'signup' && S.modalFromUpgrade ? sel : '' } })
        .then(function (r) { window.location.href = r.url; }).catch(function (e) { S.busy.connect = false; fail(e); });
    },
    submitKey: function () {
      if (!/^fr_(live|test)_[A-Za-z0-9_-]{16,}$/.test(S.keyVal.trim())) return;
      busy('key', true);
      FR.api('connect/key', { method: 'POST', body: { key: S.keyVal.trim() } }).then(function (p) { apply(p); S.busy.key = false; S.modal = null; S.keyVal = ''; toast(__( 'API key verified. Connected to FileReducer.', 'filereducer-image-optimizer' )); })
        .catch(function (e) { S.busy.key = false; S.keyErr = e.message; render(); });
    },
    askDisconnect: function () { set({ confirm: true }); },
    cancelDisconnect: function () { set({ confirm: false }); },
    disconnect: function () {
      if (S.busy.disconnect) return;
      stopBulkPoll();
      S.busy.disconnect = true; render();
      FR.api('disconnect', { method: 'POST' }).then(function (p) { S.busy.disconnect = false; apply(p); S.confirm = false; toast(__( 'Disconnected. Optimization stopped. Optimized images and backups were kept.', 'filereducer-image-optimizer' )); schedule(); }).catch(function (e) { S.busy.disconnect = false; fail(e); schedule(); });
    },
    openUpgrade: function (kind) {
      var c = FR.ctx();
      var sel = null;
      if (kind === 'pack' && c.packs.length) sel = 'pack:' + c.packs[0].id;
      else if (c.offers.length) sel = 'plan:' + c.offers[0].slug;
      else if (c.packs.length) sel = 'pack:' + c.packs[0].id;
      set({ modal: 'upgrade', upSel: sel });
    },
    pickUp: function (v) { set({ upSel: v }); },
    upPrimary: function () {
      var c = FR.ctx(), sel = c.upSel || '', back = S.d.links.wp_return || '';
      var base = S.d.links.checkout || '';
      if (!base || !sel) return;
      var q = sel.indexOf('pack:') === 0
        ? (function () {
            var pack = null;
            c.packs.forEach(function (p) { if ('pack:' + p.id === sel) pack = p; });
            return pack ? 'orderType=credits&pack=' + encodeURIComponent(pack.id) + '&credits=' + encodeURIComponent(pack.credits) : '';
          })()
        : 'orderType=plan&plan=' + encodeURIComponent(sel.slice(5)) + '&billing=monthly';
      if (!q) return;
      window.location.href = base + '?' + q + '&return=' + encodeURIComponent(back);
    },
    manage: function () { openUrl(S.d.links.manage); },
    refreshCredits: function () {
      if (S.busy.refresh) return;
      busy('refresh', true);
      refresh(true).then(function () { S.busy.refresh = false; toast(__( 'Credits refreshed.', 'filereducer-image-optimizer' )); });
    },
    bulk: function (a) { bulkAct(a); },
    rescan: function () {
      if (S.busy.bulk) return;
      S.busy.bulk = 'rescan';
      render();
      var sync = accountSync;
      FR.api('bulk').then(function (r) {
        S.d.bulk = r.bulk; S.d.stats = r.stats;
        if (r.usage && sync === accountSync) S.d.usage = r.usage;
        S.busy.bulk = ''; S.bulkLoaded = true; render(); schedule();
      }).catch(function (e) { S.busy.bulk = ''; fail(e); });
    },
    histFilter: function (f) { S.hist.filter = f; S.hist.page = 1; S.hist.rows = null; render(); loadHist(); },
    histPage: function (arg) {
      var H = S.hist, cur = H.page || 1, pages = H.pages || 1, page = cur;
      if (arg === 'prev') page = Math.max(1, cur - 1);
      else if (arg === 'next') page = Math.min(pages, cur + 1);
      else page = Math.max(1, Math.min(pages, parseInt(arg, 10) || 1));
      if (page === cur) return;
      H.page = page;
      H.rows = null;
      render();
      loadHist();
    },
    retry: function (id) {
      busy('row' + id, true);
      FR.api('optimize/' + id, { method: 'POST' }).then(function (r) {
        S.busy['row' + id] = false;
        if (r.result === 'no_credits') S.modal = 'upgrade';
        toast(r.result === 'done' ? __( 'Optimized.', 'filereducer-image-optimizer' ) : (r.message || __( 'Done.', 'filereducer-image-optimizer' )));
        loadHist(); refresh(false);
      }).catch(function (e) { S.busy['row' + id] = false; fail(e); });
    },
    restore: function (id) {
      busy('row' + id, true);
      FR.api('restore/' + id, { method: 'POST' }).then(function (r) { S.busy['row' + id] = false; toast(sprintf( __( 'Original restored for %s.', 'filereducer-image-optimizer' ), r.name )); loadHist(); refresh(false); })
        .catch(function (e) { S.busy['row' + id] = false; fail(e); });
    },
    runDiag: function () {
      S.diag.st = 'running'; render();
      FR.api('diagnostics').then(function (r) { S.diag = { st: 'done', rows: r.rows }; render(); }).catch(function (e) { S.diag.st = 'idle'; fail(e); });
    },
    media: function () { window.location.href = S.d.media_url; }
  };
  FR.actions = A;

  root.addEventListener('click', function (e) {
    var t = e.target.closest('[data-act]');
    if (t && root.contains(t)) {
      if (t.disabled) return;
      e.preventDefault();
      var fn = A[t.dataset.act];
      if (fn) fn(t.dataset.arg);
      return;
    }
    if (e.target.classList && e.target.classList.contains('fr-modal-backdrop')) A.closeModal();
  });
  root.addEventListener('input', function (e) {
    var k = e.target.dataset && e.target.dataset.input;
    if (!k) return;
    if (k === 'key') { S.keyVal = e.target.value; S.keyErr = ''; }
    render();
  });
  root.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && S.modal) A.closeModal();
    if (e.key === 'Enter' && e.target.dataset && e.target.dataset.input === 'key') A.submitKey();
  });

  render();
  if (boot.reconnect) {
    set({ modal: 'reconnect', connectMode: 'login', reconnecting: true });
    history.replaceState(null, '', boot.pageUrl + (S.page === 'dash' ? '' : '&tab=' + S.page));
  }
  refresh(true);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) refresh(true);
  });
  if (S.page === 'bulk') loadBulk();
  if (S.page === 'history') loadHist();
  if (boot.notice === 'connected') toast(__( 'Connected to FileReducer.', 'filereducer-image-optimizer' ));
  else if (boot.notice === 'cancelled') toast(__( 'Connection cancelled. Nothing was changed.', 'filereducer-image-optimizer' ));
  else if (boot.notice === 'error') toast(boot.error || __( 'Could not connect. Please try again.', 'filereducer-image-optimizer' ));
  if (boot.notice) history.replaceState(null, '', boot.pageUrl + (S.page === 'dash' ? '' : '&tab=' + S.page));
  schedule();
})();
