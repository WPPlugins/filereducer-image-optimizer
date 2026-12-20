/* FileReducer admin — Dashboard, Bulk, History views. */
(function () {
  'use strict';
  var FR = window.FileReducer, esc = FR.esc, V = (FR.views = FR.views || {});
  var __ = wp.i18n.__;
  var sprintf = wp.i18n.sprintf;
  var RATIO = { best: 0.78, balanced: 0.58, smaller: 0.44 };
  FR.PRESETS = [
    ['best', __( 'Best Quality', 'filereducer-image-optimizer' ), __( 'Visually identical to the original.', 'filereducer-image-optimizer' ), '22%'],
    ['balanced', __( 'Balanced', 'filereducer-image-optimizer' ), __( 'Recommended for most sites.', 'filereducer-image-optimizer' ), '42%'],
    ['smaller', __( 'Smaller Size', 'filereducer-image-optimizer' ), __( 'Maximum savings, slight softening.', 'filereducer-image-optimizer' ), '56%']
  ];
  var pill = { optimized: 'fr-status--ok', failed: 'fr-status--danger', restored: 'fr-status--accent', skipped: 'fr-status--muted' };
  var label = { optimized: __( 'Optimized', 'filereducer-image-optimizer' ), failed: __( 'Failed', 'filereducer-image-optimizer' ), restored: __( 'Restored', 'filereducer-image-optimizer' ), skipped: __( 'Skipped', 'filereducer-image-optimizer' ) };

  /* Below 1%, keep one decimal so a large run does not sit at 0%. The bar uses the real fraction. */
  function progressLabel(done, total) {
    done = +done || 0;
    total = +total || 0;
    if (done <= 0 || total <= 0) return { text: '0', width: 0 };
    var raw = done / total * 100;
    if (raw < 1) {
      var tenth = Math.round(raw * 10) / 10;
      if (tenth < 0.1) tenth = 0.1;
      return { text: tenth.toFixed(1), width: raw };
    }
    return { text: String(Math.round(raw)), width: raw };
  }

  function btn(act, text, cls, arg, extra) {
    return '<button type="button" class="fr-btn ' + (cls || 'fr-btn--primary') + '" data-act="' + act + '"' + (arg != null ? ' data-arg="' + esc(arg) + '"' : '') + (extra || '') + '>' + text + '</button>';
  }
  /* Shows a spinner on the clicked bulk action until that request finishes. */
  function bulkBtn(action, idle, busyText, cls, forceOff) {
    var on = FR.S.busy.bulk === action, lock = !!FR.S.busy.bulk || !!forceOff;
    return btn('bulk', on ? '<span class="fr-spinner"></span>' + busyText : idle, (cls || 'fr-btn--primary') + (on ? ' is-loading' : ''), action, lock ? ' disabled aria-busy="' + (on ? 'true' : 'false') + '"' : '');
  }
  /* Same Pause / Resume / Stop pair on the dashboard and on Bulk Optimize. */
  function runButtons(state) {
    var stop = bulkBtn('cancel', FR.icon.stop + __( 'Stop', 'filereducer-image-optimizer' ), __( 'Stopping…', 'filereducer-image-optimizer' ), 'fr-btn--danger fr-btn--sm');
    if (state === 'running') return bulkBtn('pause', FR.icon.pause + __( 'Pause', 'filereducer-image-optimizer' ), __( 'Pausing…', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--sm') + stop;
    if (state === 'paused' || state === 'blocked') return bulkBtn('resume', FR.icon.play + __( 'Resume', 'filereducer-image-optimizer' ), __( 'Resuming…', 'filereducer-image-optimizer' ), 'fr-btn--primary fr-btn--sm') + stop;
    return '';
  }
  function bulkLink(action, act, idle, busyText, cls) {
    var on = FR.S.busy.bulk === action, lock = !!FR.S.busy.bulk;
    return '<button type="button" class="' + cls + (on ? ' is-loading' : '') + '" data-act="' + act + '"' + (act === 'bulk' ? ' data-arg="' + action + '"' : '') + (lock ? ' disabled aria-busy="' + (on ? 'true' : 'false') + '"' : '') + '>' + (on ? '<span class="fr-spinner"></span>' + busyText : idle) + '</button>';
  }
  FR.btn = btn;
  /* Orange (10% left) and red (5% left) both offer a plan or a credit pack. */
  FR.creditChoices = function (tone) {
    var planCls = tone === 'dark' ? 'fr-btn--white fr-btn--sm' : 'fr-btn--secondary fr-btn--sm';
    var buyCls = tone === 'dark' ? 'fr-btn--secondary fr-btn--sm' : 'fr-btn--primary fr-btn--sm';
    return '<div class="fr-row">' + btn('openUpgrade', __( 'Upgrade plan', 'filereducer-image-optimizer' ), planCls, 'plan') + btn('openUpgrade', __( 'Buy credits', 'filereducer-image-optimizer' ), buyCls, 'pack') + '</div>';
  };
  function card(inner, cls) { return '<section class="fr-card ' + (cls || 'fr-card--pad') + '">' + inner + '</section>'; }

  /* ---------- Dashboard ---------- */
  V.dash = function (c) {
    var d = FR.S.d, st = d.settings, s = d.stats, h = '<div class="fr-stack">';
    if (!c.started) {
      h += card('<div class="fr-grid-split"><div class="fr-stack-md" style="align-items:flex-start">' +
        '<span class="fr-eyebrow fr-eyebrow--accent">' + __( 'Connect your account', 'filereducer-image-optimizer' ) + '</span>' +
        '<h2 class="fr-h2">' + __( 'Optimize images with your FileReducer credits', 'filereducer-image-optimizer' ) + '</h2>' +
        '<p class="fr-body">' + __( 'This site uses your FileReducer account. Connect it, then compress images from the Media Library. No guest account is created.', 'filereducer-image-optimizer' ) + '</p>' +
        '<div class="fr-row" style="padding-top:8px">' + btn('openConnect', __( 'Connect account', 'filereducer-image-optimizer' )) + btn('openSignup', __( 'Create account', 'filereducer-image-optimizer' ), 'fr-btn--secondary') + '</div>' +
        '<span class="fr-fine">' + sprintf( __( 'By connecting, you agree to the %1$s and %2$s.', 'filereducer-image-optimizer' ), '<a href="' + esc(d.links.terms) + '" target="_blank" rel="noopener">' + __( 'Terms of Service', 'filereducer-image-optimizer' ) + '</a>', '<a href="' + esc(d.links.privacy) + '" target="_blank" rel="noopener">' + __( 'Privacy Policy', 'filereducer-image-optimizer' ) + '</a>' ) + '</span></div>' +
        '<div class="fr-inset fr-inset--fill" style="gap:14px;padding:20px"><span class="fr-eyebrow">' + __( 'What is sent to FileReducer', 'filereducer-image-optimizer' ) + '</span>' + FR.privacyList() + '</div></div>');
    }
    if (c.guest && !d.banner_hidden) {
      h += '<div class="fr-card fr-banner"><div class="fr-banner-text"><span class="fr-eyebrow fr-eyebrow--accent">' + __( 'Old guest key', 'filereducer-image-optimizer' ) + '</span><h2 class="fr-h4">' + __( 'Connect an account to keep optimizing', 'filereducer-image-optimizer' ) + '</h2>' +
        '<p class="fr-small" style="font-size:13px;line-height:1.6">' + __( 'This site still has a guest key from an older version. The plugin does not create guest users.', 'filereducer-image-optimizer' ) + '</p></div>' +
        '<div class="fr-row">' + btn('openConnect', __( 'Connect account', 'filereducer-image-optimizer' )) + '<button type="button" class="fr-btn fr-btn--ghost" aria-label="' + esc(__( 'Dismiss', 'filereducer-image-optimizer' )) + '" data-act="dismissBanner">' + FR.icon.x() + '</button></div></div>';
    }
    if (c.pk === 'free' && !c.packOnly) {
      h += '<div class="fr-card fr-banner"><div class="fr-banner-text"><span class="fr-eyebrow fr-eyebrow--accent">' + sprintf( __( 'Free plan · %s', 'filereducer-image-optimizer' ), c.perMonth('free') ) + '</span><h2 class="fr-h4">' + __( 'Optimize your whole library at once', 'filereducer-image-optimizer' ) + '</h2>' +
        '<p class="fr-small" style="font-size:13px">' + sprintf( __( 'Pro includes %s.', 'filereducer-image-optimizer' ), c.perMonth('pro') ) + '</p></div>' + btn('openUpgrade', __( 'Upgrade to Pro', 'filereducer-image-optimizer' )) + '</div>';
    }
    var saved = Math.max(0, (+s.orig || 0) - (+s.opt || 0));
    var libPct = s.supported ? Math.round(s.done / s.supported * 100) : 0;
    var bulkState = d.bulk && d.bulk.state;
    var run = bulkState === 'running' || bulkState === 'paused' || bulkState === 'blocked';
    var ringTotal = run ? (+d.bulk.total || 0) : (+s.supported || 0);
    var ringDone = run ? (+d.bulk.processed || 0) : (+s.done || 0);
    var ring = progressLabel(ringDone, ringTotal);
    var ringPct = ring.width;
    var ringOff = (364.4 * (1 - ringPct / 100)).toFixed(1);
    var ringCaption = bulkState === 'paused' || bulkState === 'blocked' ? __( 'Paused', 'filereducer-image-optimizer' ) : (!run && ringPct >= 100 && s.done ? __( 'Complete', 'filereducer-image-optimizer' ) : (run ? __( 'Processed', 'filereducer-image-optimizer' ) : __( 'Done', 'filereducer-image-optimizer' )));
    var ringTone = bulkState === 'paused' || bulkState === 'blocked' ? ' is-warn' : (!run && ringPct >= 100 ? ' is-ok' : '');
    var caughtUp = '<span class="fr-row fr-ok-text" style="font-size:12.5px;font-weight:700;gap:6px">' + FR.icon.check(13, 'currentColor') + __( 'All caught up', 'filereducer-image-optimizer' ) + '</span>';
    var runControls = runButtons(bulkState);
    var startBtn = !c.started
      ? btn('openConnect', __( 'Connect account', 'filereducer-image-optimizer' ), 'fr-btn--primary fr-btn--sm')
      : runControls
        ? runControls
        : s.eligible > 0
          ? bulkBtn('start', sprintf( __( 'Optimize %s more', 'filereducer-image-optimizer' ), s.eligible ), __( 'Starting…', 'filereducer-image-optimizer' ), 'fr-btn--primary fr-btn--sm')
          : caughtUp;
    var showDetails = run || ((bulkState === 'done' || bulkState === 'cancelled') && d.bulk && d.bulk.processed > 0);
    var detailsBtn = showDetails ? btn('go', run ? __( 'View progress', 'filereducer-image-optimizer' ) : __( 'View details', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--sm', 'bulk') : '';
    h += '<div class="fr-grid-dash">' + card('<div class="fr-dash-main"><div class="fr-stat"><div class="fr-stack-md"><span class="fr-eyebrow">' + __( 'Storage saved', 'filereducer-image-optimizer' ) + '</span>' +
      '<span class="fr-stat-big fr-num">' + FR.fmt(saved) + '</span><span class="fr-stat-line">' + sprintf( __( '%1$s → %2$s across %3$s images', 'filereducer-image-optimizer' ), FR.fmt(s.orig), FR.fmt(s.opt), s.done ) + '</span></div>' +
      '<div class="fr-ring' + (bulkState === 'running' ? ' is-run' : '') + '" aria-label="' + sprintf( __( '%1$s%% %2$s', 'filereducer-image-optimizer' ), ring.text, ringCaption ) + '"><span class="fr-ring-spin"><svg width="148" height="148" viewBox="0 0 148 148">' +
      '<circle class="fr-ring-track" cx="74" cy="74" r="58"></circle>' +
      (ringPct > 0 ? '<circle class="fr-ring-value' + ringTone + '" cx="74" cy="74" r="58" stroke-dasharray="364.4" stroke-dashoffset="' + ringOff + '"></circle>' : '') +
      '</svg></span><span class="fr-ring-label"><b class="fr-num">' + ring.text + '%</b><small>' + ringCaption + '</small></span></div></div>' +
      '<div class="fr-inset"><div class="fr-between"><span class="fr-stat-line">' + sprintf( __( '%1$s of %2$s images optimized', 'filereducer-image-optimizer' ), '<strong class="fr-strong fr-num" style="font-weight:800">' + s.done + '</strong>', s.supported ) + '</span>' +
      '<span class="fr-row">' + detailsBtn + startBtn + '</span>' +
      '</div><span class="fr-progress"><span style="width:' + libPct + '%"></span></span>' + compressingNow(d, bulkState) + '</div>' +
      '<div class="fr-switch-grid">' + tile('auto', __( 'Auto-optimize', 'filereducer-image-optimizer' ), __( 'Compress new uploads automatically', 'filereducer-image-optimizer' ), st.auto) + tile('serve', __( 'Use compressed URLs', 'filereducer-image-optimizer' ), __( 'Pages load the FileReducer copy', 'filereducer-image-optimizer' ), st.serve) + '</div></div>', 'fr-card--pad') +
      creditsCard(c) + '</div>';

    if (!s.done) {
      h += '<div class="fr-card fr-card--dashed fr-between"><div class="fr-stack-sm"><strong class="fr-h5">' + __( 'No images optimized yet', 'filereducer-image-optimizer' ) + '</strong><span class="fr-small">' + __( 'Optimize from the Media Library, or scan everything with Bulk Optimize.', 'filereducer-image-optimizer' ) + '</span></div>' +
        '<div class="fr-row">' + btn('media', __( 'Media Library', 'filereducer-image-optimizer' ), 'fr-btn--secondary') + btn('go', __( 'Bulk Optimize', 'filereducer-image-optimizer' ), 'fr-btn--primary', 'bulk') + '</div></div>';
    }
    var live = d.bulk || {}, now = live.current ? sprintf( __( 'Now: %s', 'filereducer-image-optimizer' ), live.current ) : (live.state === 'running' ? __( 'Optimizing…', 'filereducer-image-optimizer' ) : '');
    h += '<section class="fr-card fr-card--flush"><div class="fr-log-head"><div class="fr-row" style="gap:10px"><h2 class="fr-h5">' + __( 'Recent activity', 'filereducer-image-optimizer' ) + '</h2><span class="fr-live"><span class="fr-dot fr-dot--ok fr-dot--pulse"></span>' + __( 'Live', 'filereducer-image-optimizer' ) + '</span></div>' +
      '<span class="fr-row" style="gap:14px"><span class="fr-fine" style="font-weight:600;max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(now) + '</span><button type="button" class="fr-link" data-act="go" data-arg="history">' + __( 'View history', 'filereducer-image-optimizer' ) + FR.icon.chev + '</button></span></div>';
    var reports = activityReports(d);
    if (!reports.length) h += '<div class="fr-log-row fr-small" style="color:var(--fr-text-3)">' + (live.state === 'running' ? __( 'Starting…', 'filereducer-image-optimizer' ) : __( 'No activity yet.', 'filereducer-image-optimizer' )) + '</div>';
    reports.forEach(function (x) { h += logRow(x); });
    return h + '</section></div>';
  };

  /* Current file under the progress bar, extension included. Dots step in plain text. */
  function compressingNow(d, state) {
    if (state !== 'running' && state !== 'paused' && state !== 'blocked') return '';
    var name = (d.bulk && d.bulk.current) || '';
    if (state !== 'running') {
      var held = name ? name + (state === 'blocked' ? ' — ' + __( 'out of credits', 'filereducer-image-optimizer' ) : ' — ' + __( 'paused', 'filereducer-image-optimizer' )) : (state === 'blocked' ? __( 'Out of credits', 'filereducer-image-optimizer' ) : __( 'Paused', 'filereducer-image-optimizer' ));
      return '<span class="fr-now is-idle">' + esc(held) + '</span>';
    }
    if (!name) return '';
    return '<span class="fr-now"><span class="fr-now-spin" aria-hidden="true"><svg viewBox="0 0 16 16"><circle class="fr-now-track" cx="8" cy="8" r="6"></circle><circle class="fr-now-arc" cx="8" cy="8" r="6"></circle></svg></span><span class="fr-now-copy"><span class="fr-now-name">' + esc(name) + '</span><span class="fr-now-dots">.</span></span></span>';
  }

  function activityReports(d) {
    var rows = [], seen = {};
    ((d.bulk && d.bulk.log) || []).forEach(function (x) {
      rows.push(x);
      seen[x.name] = true;
    });
    (d.recent || []).forEach(function (r) {
      if (seen[r.name]) return;
      seen[r.name] = true;
      var result = r.status === 'optimized' ? 'done' : r.status === 'skipped' ? 'skipped' : r.status === 'restored' ? 'restored' : 'failed';
      rows.push({
        id: r.attachment,
        name: r.name,
        orig: r.orig,
        opt: r.opt,
        result: result,
        error: r.error || '',
        can_retry: !!r.can_retry
      });
    });
    return rows.slice(0, 8);
  }
  function logRow(x) {
    var e = FR.ext(x.name), ok = x.result === 'done', ignored = x.result === 'ignored', skip = x.result === 'skipped' || ignored, restored = x.result === 'restored';
    var failed = !ok && !skip && !restored;
    var busy = x.id && FR.S.busy['row' + x.id];
    var canRetry = typeof x.can_retry === 'boolean' ? x.can_retry : failed;
    var retry = canRetry && x.id ? btn('retry', busy ? '<span class="fr-spinner"></span>' + __( 'Retrying…', 'filereducer-image-optimizer' ) : __( 'Retry', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--xs' + (busy ? ' is-loading' : ''), x.id, busy ? ' disabled aria-busy="true"' : '') : '';
    var whyText = x.error || (ignored ? __( 'Already in progress', 'filereducer-image-optimizer' ) : '');
    var why = !ok && !restored && whyText ? '<span class="fr-fine fr-log-why">' + esc(whyText) + '</span>' : '';
    var word = ok ? '−' + FR.pct(x.orig, x.opt) + '%' : skip ? __( 'Skipped', 'filereducer-image-optimizer' ) : restored ? __( 'Restored', 'filereducer-image-optimizer' ) : __( 'Failed', 'filereducer-image-optimizer' );
    return '<div class="fr-log-row"><span class="fr-ext fr-ext--sm ' + FR.extCls(e) + '">' + esc(e || '—') + '</span><span class="fr-log-file"><span class="fr-file-name">' + esc(x.name) + '</span>' + why + '</span>' +
      '<span class="fr-fine fr-num fr-hide-sm" style="font-weight:600;white-space:nowrap">' + (ok ? FR.fmt(x.orig) + ' → ' + FR.fmt(x.opt) : FR.fmt(x.orig)) + '</span>' +
      '<span class="fr-log-res fr-num ' + (ok ? 'fr-ok-text' : failed ? 'fr-danger-text' : '') + '">' + word + '</span>' + retry + '</div>';
  }

  function tile(k, title, sub, on) {
    return '<div class="fr-switch-tile" data-act="toggle" data-arg="' + k + '" role="switch" aria-checked="' + (on ? 'true' : 'false') + '" tabindex="0"><span class="fr-switch-tile-text"><b>' + title + '</b><small>' + sub + '</small></span>' +
      '<span class="fr-switch fr-switch--sm' + (on ? ' is-on' : '') + '"></span></div>';
  }

  function creditsCard(c) {
    if (!c.started) {
      return '<section class="fr-card-dark"><span class="fr-eyebrow">' + __( 'Credits', 'filereducer-image-optimizer' ) + '</span>' +
        '<p style="margin:0;font-size:15px;font-weight:700;line-height:1.45;color:#f4f4f8">' + __( 'Connect your FileReducer account to compress images.', 'filereducer-image-optimizer' ) + '</p>' +
        '<p class="fr-dark-muted" style="font-size:13px">' + sprintf( __( 'A free account includes %s.', 'filereducer-image-optimizer' ), c.perMonth('free') ) + '</p>' +
        '<button type="button" class="fr-btn fr-btn--white fr-btn--block fr-push" data-act="openConnect">' + __( 'Connect', 'filereducer-image-optimizer' ) + '</button></section>';
    }
    var chip = c.out ? '<span class="fr-dark-chip is-danger">' + __( 'No credits', 'filereducer-image-optimizer' ) + '</span>' : c.critical ? '<span class="fr-dark-chip is-danger">' + __( 'Low credit', 'filereducer-image-optimizer' ) + '</span>' : c.low ? '<span class="fr-dark-chip is-warn">' + __( 'Running low', 'filereducer-image-optimizer' ) + '</span>' : '';
    var h = '<section class="fr-card-dark"><div class="fr-between"><span class="fr-row" style="gap:8px"><span class="fr-eyebrow">' + __( 'Credits', 'filereducer-image-optimizer' ) + '</span>' + chip + '</span>' + (c.renewLabel ? '<span class="fr-dark-chip">' + esc(c.renewLabel) + '</span>' : '') + '</div>' +
      '<div class="fr-stack-sm"><span class="fr-dark-big fr-num">' + c.remLabel + '</span><span class="fr-dark-muted">' + sprintf( __( 'of %s credits left', 'filereducer-image-optimizer' ), c.limitLabel ) + '</span></div>' +
      '<span class="fr-progress fr-progress--dark"><span class="' + c.darkBarCls + '" style="width:' + c.leftPct + '"></span></span>';
    if (c.buckets.length) {
      h += '<div class="fr-stack-md" style="padding:14px;border-radius:12px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);font-size:12.5px;gap:10px">' + c.buckets.map(function (b) {
        return '<div class="fr-between" style="align-items:flex-start;flex-wrap:nowrap"><span class="fr-stack-sm" style="gap:2px"><b>' + esc(b.label) + '</b><span class="fr-dark-muted" style="font-size:11.5px;color:#8b8ba3">' + esc(b.note) + '</span></span><b class="fr-num" style="white-space:nowrap">' + FR.num(b.left) + ' / ' + FR.num(b.limit) + '</b></div>';
      }).join('') + '</div>';
    }
    h += '<div class="fr-dark-rows"><div><span class="k">' + __( 'Cost', 'filereducer-image-optimizer' ) + '</span><span class="v">' + sprintf( __( '1 credit / %s MB', 'filereducer-image-optimizer' ), FR.num(c.creditMb) ) + '</span></div><div><span class="k">' + __( 'Thumbnails', 'filereducer-image-optimizer' ) + '</span><span class="v">' + __( 'Included', 'filereducer-image-optimizer' ) + '</span></div></div>';
    if (c.low || c.critical || c.out) {
      var msg = c.out ? __( 'No credits left', 'filereducer-image-optimizer' ) : c.critical ? __( '5% or less left — about to run out', 'filereducer-image-optimizer' ) : __( '10% or less left', 'filereducer-image-optimizer' );
      var actions = c.pk === 'guest' ? '<button type="button" class="fr-btn fr-btn--white fr-btn--sm" data-act="upPrimary">' + esc(c.up.cta) + '</button>' : FR.creditChoices('dark');
      h += '<div class="fr-dark-alert' + (c.low ? ' is-warn' : '') + '"><span>' + msg + '</span>' + actions + '</div>';
    }
    h += '<button type="button" class="fr-btn fr-btn--white fr-btn--block fr-push" data-act="go" data-arg="account">' + __( 'Account & credits', 'filereducer-image-optimizer' ) + '</button>';
    return h + '</section>';
  }
  FR.creditsCard = creditsCard;

  /* ---------- Bulk ---------- */
  V.bulk = function (c) {
    var S = FR.S, d = S.d, s = d.stats, b = d.bulk || {}, st = d.settings;
    var h = '<div class="fr-stack"><div class="fr-stack-sm"><h2 class="fr-page-title">' + __( 'Bulk Optimize', 'filereducer-image-optimizer' ) + '</h2><span class="fr-page-sub">' + __( 'Compress every image in your Media Library in one go.', 'filereducer-image-optimizer' ) + '</span></div>';
    if (!c.started) {
      return h + card('<div class="fr-stack-md" style="align-items:flex-start"><h3 class="fr-h3">' + __( 'Connect your account first', 'filereducer-image-optimizer' ) + '</h3><p class="fr-body">' + __( 'Bulk optimization uses the credits on your FileReducer account. Nothing is sent until you connect.', 'filereducer-image-optimizer' ) + '</p>' + btn('openConnect', __( 'Connect account', 'filereducer-image-optimizer' )) + '</div>') + '</div>';
    }
    if (!S.bulkLoaded) {
      return h + '<div class="fr-card fr-empty"><span class="fr-spinner fr-spinner--lg"></span><strong style="font-size:14px;font-weight:800">' + __( 'Checking your Media Library…', 'filereducer-image-optimizer' ) + '</strong><span class="fr-small" style="color:var(--fr-text-3)">' + __( 'Scanning is free and doesn’t change any files.', 'filereducer-image-optimizer' ) + '</span></div></div>';
    }
    var active = ['running', 'paused', 'blocked', 'done', 'cancelled'].indexOf(b.state) > -1;
    var main = '';
    if (!active && s.eligible > 0) {
      var preset = st.preset || 'balanced', before = s.est ? s.est.before : 0, after = Math.round(before * (RATIO[preset] || RATIO.balanced));
      var pack = c.packOnly || c.pk === 'pack';
      /* Credits follow file size. Very large libraries are measured on a sample, then scaled up. */
      var counted = (s.est && +s.est.counted) || s.eligible;
      var cost = Math.max(0.01, before / 1048576 / c.creditMb * Math.max(1, s.eligible / counted));
      var credit = c.rem <= 0 ? { cls: 'fr-box--danger', dot: 'fr-dot--danger', title: __( 'No credits left', 'filereducer-image-optimizer' ), text: pack ? __( 'Your credit pack is used up. Upgrade your plan or buy more credits.', 'filereducer-image-optimizer' ) : sprintf( __( 'Your credits renew on %s. Get more credits to start now.', 'filereducer-image-optimizer' ), c.renewOn ), short: true }
        : c.rem >= cost ? { cls: 'fr-inset--fill', dot: 'fr-dot--ok', title: sprintf( __( 'Uses about %1$s of your %2$s credits', 'filereducer-image-optimizer' ), FR.num(cost), c.remLabel ), text: sprintf( __( 'About %s credits left after this run.', 'filereducer-image-optimizer' ), FR.num(c.rem - cost) ) }
        : { cls: c.low ? 'fr-box--warn' : 'fr-box--danger', dot: c.low ? 'fr-dot--warn' : 'fr-dot--danger', title: __( 'Not enough credits for all images', 'filereducer-image-optimizer' ), text: sprintf( __( 'About %1$s credits are needed and %2$s are left. Images are optimized until credits run out', 'filereducer-image-optimizer' ), FR.num(cost), c.remLabel ) + (pack ? '.' : sprintf( __( '. Credits renew on %s.', 'filereducer-image-optimizer' ), c.renewOn )), short: true };
      main = '<div class="fr-stack" style="padding:28px"><div class="fr-stack-sm" style="gap:8px"><span class="fr-eyebrow fr-eyebrow--accent">' + __( 'Ready', 'filereducer-image-optimizer' ) + '</span><h3 class="fr-bulk-hero">' + sprintf( __( '%s images can be optimized', 'filereducer-image-optimizer' ), '<span class="fr-num">' + s.eligible + '</span>' ) + '</h3>' +
        '<p class="fr-body">' + sprintf( __( 'Estimated savings %1$s (%2$s%% smaller) — from %3$s to %4$s.', 'filereducer-image-optimizer' ), '<strong class="fr-strong fr-num" style="font-weight:800">' + FR.fmt(before - after) + '</strong>', FR.pct(before, after), FR.fmt(before), FR.fmt(after) ) + '</p></div>' +
        '<div class="fr-stack-md" style="gap:10px"><span class="fr-small" style="font-weight:700">' + __( 'Compression level', 'filereducer-image-optimizer' ) + '</span><div class="fr-segment">' + FR.PRESETS.map(function (p) {
          return '<button type="button" class="' + (preset === p[0] ? 'is-active' : '') + '" data-act="preset" data-arg="' + p[0] + '"><b>' + p[1] + '</b><small>' + sprintf( __( '~%s smaller', 'filereducer-image-optimizer' ), p[3] ) + '</small></button>';
        }).join('') + '</div></div>' +
        '<div class="fr-box ' + credit.cls + '" style="' + (credit.cls === 'fr-inset--fill' ? 'border:1px solid var(--fr-border)' : '') + '"><span class="fr-dot fr-dot--lg ' + credit.dot + '" style="margin-top:6px"></span><div class="fr-stack-sm" style="gap:2px;min-width:0"><span style="font-size:13px;font-weight:800">' + esc(credit.title) + '</span><span class="fr-small">' + esc(credit.text) + '</span></div>' +
        (credit.short ? (c.pk === 'guest' ? '<button type="button" class="fr-link" style="margin-left:auto" data-act="upPrimary">' + esc(c.up.cta) + ' →</button>' : FR.creditChoices()) : '') + '</div>' +
        '<div class="fr-row" style="gap:12px">' + bulkBtn('start', FR.icon.bolt + sprintf( __( 'Optimize %s images', 'filereducer-image-optimizer' ), s.eligible ), __( 'Starting…', 'filereducer-image-optimizer' ), 'fr-btn--primary fr-btn--lg', c.rem <= 0) + '<span class="fr-fine">' + __( 'Runs in the background — you can leave this page.', 'filereducer-image-optimizer' ) + '</span></div></div>';
    } else if (!active) {
      main = '<div class="fr-empty"><span class="fr-empty-icon">' + FR.icon.check(22) + '</span><h3 class="fr-h3">' + __( 'Your library is fully optimized', 'filereducer-image-optimizer' ) + '</h3><p class="fr-small" style="max-width:420px;font-size:13px">' + (st.auto ? __( 'New uploads are optimized automatically.', 'filereducer-image-optimizer' ) : __( 'Turn on auto-optimize to compress new uploads.', 'filereducer-image-optimizer' )) + ' ' + __( 'Come back after adding more images.', 'filereducer-image-optimizer' ) + '</p></div>';
    } else {
      main = progress(c, b, s);
    }
    var t = (s.done + s.eligible + s.failed + s.unsupported) || 1, f = function (n) { return (n / t * 100).toFixed(1) + '%'; };
    var aside = '<aside class="fr-card fr-card--pad-sm fr-stack-md" style="gap:16px"><div class="fr-between"><h3 style="font-size:14px;font-weight:800">' + __( 'Library overview', 'filereducer-image-optimizer' ) + '</h3>' +
      (['running', 'paused'].indexOf(b.state) < 0 ? bulkLink('rescan', 'rescan', FR.icon.rescan + __( 'Rescan', 'filereducer-image-optimizer' ), __( 'Rescanning…', 'filereducer-image-optimizer' ), 'fr-link') : '') + '</div>' +
      '<div class="fr-stackbar"><span style="width:' + f(s.done) + ';background:var(--fr-ok)"></span><span style="width:' + f(s.eligible) + ';background:var(--fr-accent)"></span><span style="width:' + f(s.failed) + ';background:var(--fr-danger)"></span><span style="width:' + f(s.unsupported) + ';background:var(--fr-border-strong)"></span></div>' +
      '<ul class="fr-legend">' + [['fr-dot--ok', __( 'Optimized', 'filereducer-image-optimizer' ), s.done], ['fr-dot--accent', __( 'Not optimized yet', 'filereducer-image-optimizer' ), s.eligible], ['fr-dot--danger', __( 'Failed earlier', 'filereducer-image-optimizer' ), s.failed], ['fr-dot--muted', __( 'Unsupported (SVG, GIF)', 'filereducer-image-optimizer' ), s.unsupported]].map(function (r) {
        return '<li><span class="fr-dot fr-dot--lg ' + r[0] + '"></span><span class="k">' + r[1] + '</span><span class="v fr-num">' + r[2] + '</span></li>';
      }).join('') + '</ul>' +
      '<ul class="fr-overview-notes">' + [sprintf( __( '1 credit per %s MB of images, thumbnails free', 'filereducer-image-optimizer' ), FR.num(c.creditMb) ), st.serve ? __( 'Pages use the compressed FileReducer URL', 'filereducer-image-optimizer' ) : __( 'Compressed files are saved; original URLs stay', 'filereducer-image-optimizer' ), __( 'Originals stay in the uploads folder', 'filereducer-image-optimizer' )].map(function (x) { return '<li>' + FR.icon.check(13) + '<span>' + x + '</span></li>'; }).join('') + '</ul></aside>';
    return h + '<div class="fr-grid-bulk"><div class="fr-card fr-card--flush">' + main + '</div>' + aside + '</div></div>';
  };

  function progress(c, b, s) {
    var tone = { running: ['fr-eyebrow--accent', 'fr-dot--accent', ''], paused: ['', 'fr-dot--muted', 'background:var(--fr-text-3)'], blocked: ['fr-danger-text', 'fr-dot--danger', 'background:var(--fr-danger)'], done: ['fr-ok-text', 'fr-dot--ok', 'background:var(--fr-ok)'], cancelled: ['', 'fr-dot--muted', 'background:var(--fr-text-3)'] }[b.state];
    var text = { running: __( 'Optimizing', 'filereducer-image-optimizer' ), paused: __( 'Paused', 'filereducer-image-optimizer' ), blocked: __( 'Out of credits', 'filereducer-image-optimizer' ), done: __( 'Complete', 'filereducer-image-optimizer' ), cancelled: __( 'Stopped', 'filereducer-image-optimizer' ) }[b.state];
    var prog = progressLabel(b.processed, b.total), left = Math.max(0, b.total - b.processed), idle = ['running', 'paused'].indexOf(b.state) < 0;
    var h = '<div class="fr-stack" style="padding:28px"><div class="fr-between" style="align-items:flex-end;flex-wrap:nowrap"><div class="fr-stack-sm" style="min-width:0"><span class="fr-eyebrow fr-row ' + tone[0] + '" style="gap:8px">' +
      (b.state === 'running' ? '<span class="fr-spinner" style="width:12px;height:12px"></span>' : '<span class="fr-dot ' + tone[1] + '" style="width:7px;height:7px"></span>') + text + '</span>' +
      '<h3 class="fr-h2 fr-num">' + sprintf( __( '%1$s of %2$s images', 'filereducer-image-optimizer' ), b.processed, b.total ) + '</h3></div><span class="fr-bulk-pct fr-num">' + prog.text + '%</span></div>' +
      '<div class="fr-progress fr-progress--lg"><span style="width:' + prog.width + '%;' + tone[2] + '"></span></div>' +
      compressingNow({ bulk: b }, b.state) +
      '<div class="fr-kpis"><div><small>' + __( 'Optimized', 'filereducer-image-optimizer' ) + '</small><b class="fr-num">' + b.ok + '</b></div><div><small>' + __( 'Space saved', 'filereducer-image-optimizer' ) + '</small><b class="fr-num fr-ok-text">' + FR.fmt(b.saved) + '</b></div><div><small>' + __( 'Remaining', 'filereducer-image-optimizer' ) + '</small><b class="fr-num">' + left + '</b></div><div><small>' + __( 'Failed', 'filereducer-image-optimizer' ) + '</small><b class="fr-num ' + (b.failed ? 'fr-danger-text' : '') + '" style="' + (b.failed ? '' : 'color:var(--fr-text-3)') + '">' + b.failed + '</b></div></div>';
    if (b.state === 'blocked') {
      var pack = c.packOnly || c.pk === 'pack', done = sprintf( __( '%1$s optimized, %2$s not touched.', 'filereducer-image-optimizer' ), b.ok, left );
      h += '<div class="fr-box fr-box--danger fr-between"><div class="fr-stack-sm" style="gap:4px;min-width:0"><span style="font-size:13.5px;font-weight:800">' + (pack ? __( 'Your credit pack is used up', 'filereducer-image-optimizer' ) : __( 'Your credits have run out', 'filereducer-image-optimizer' )) + '</span><span class="fr-small">' + esc(done + (pack ? ' ' + __( 'Upgrade your plan or buy more credits to continue.', 'filereducer-image-optimizer' ) : ' ' + sprintf( __( 'Credits renew on %s — resume then, or get more now.', 'filereducer-image-optimizer' ), c.renewOn ))) + '</span></div>' +
        '<div class="fr-row">' + bulkBtn('resume', FR.icon.play + __( 'Resume', 'filereducer-image-optimizer' ), __( 'Resuming…', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--sm') + (c.pk === 'guest' ? btn('openUpgrade', __( 'Connect account', 'filereducer-image-optimizer' ), 'fr-btn--dark fr-btn--sm', null, FR.S.busy.bulk ? ' disabled' : '') : FR.creditChoices()) + '</div></div>';
    }
    if (b.state === 'done') h += '<div class="fr-box fr-box--ok" style="align-items:center;font-size:13px;font-weight:700;padding:14px 16px">' + FR.icon.check() + esc(b.failed ? sprintf( __( '%1$s optimized, %2$s failed — retry below.', 'filereducer-image-optimizer' ), b.ok, b.failed ) : sprintf( __( '%s optimized. All done.', 'filereducer-image-optimizer' ), b.ok )) + '</div>';
    h += '<div class="fr-row">' +
      (b.state === 'running' || b.state === 'paused' ? runButtons(b.state) : '') +
      (b.state === 'blocked' ? bulkBtn('cancel', FR.icon.stop + __( 'Stop', 'filereducer-image-optimizer' ), __( 'Stopping…', 'filereducer-image-optimizer' ), 'fr-btn--danger fr-btn--sm') : '') +
      (idle && s.eligible > 0 && b.state !== 'blocked' ? bulkBtn('start', sprintf( __( 'Optimize %s remaining', 'filereducer-image-optimizer' ), s.eligible ), __( 'Starting…', 'filereducer-image-optimizer' ), 'fr-btn--primary') : '') +
      (idle && s.failed > 0 ? bulkBtn('retry', sprintf( __( 'Retry %s failed', 'filereducer-image-optimizer' ), s.failed ), __( 'Retrying…', 'filereducer-image-optimizer' ), 'fr-btn--secondary') : '') +
      (idle ? btn('go', __( 'View in History', 'filereducer-image-optimizer' ), 'fr-btn--secondary', 'history', FR.S.busy.bulk ? ' disabled' : '') : '') +
      '</div></div>';
    h += '<div class="fr-log-head"><span class="fr-eyebrow" style="letter-spacing:.14em;font-size:11px">' + __( 'Live activity', 'filereducer-image-optimizer' ) + '</span></div>';
    var log = b.log || [];
    if (!log.length) h += '<div class="fr-log-row fr-small" style="color:var(--fr-text-3)">' + __( 'Starting…', 'filereducer-image-optimizer' ) + '</div>';
    log.forEach(function (x) { h += logRow(x); });
    return h;
  }

  /* ---------- History ---------- */
  V.history = function () {
    var H = FR.S.hist, n = H.counts || {};
    var h = '<div class="fr-stack"><div class="fr-between" style="align-items:flex-end;gap:16px"><div class="fr-stack-sm"><h2 class="fr-page-title">' + __( 'History', 'filereducer-image-optimizer' ) + '</h2><span class="fr-page-sub">' + __( 'The latest result for each image. Retry updates that row.', 'filereducer-image-optimizer' ) + '</span></div>' +
      '<div class="fr-filters">' + [['all', __( 'All', 'filereducer-image-optimizer' )], ['optimized', __( 'Optimized', 'filereducer-image-optimizer' )], ['failed', __( 'Failed', 'filereducer-image-optimizer' )], ['restored', __( 'Restored', 'filereducer-image-optimizer' )], ['skipped', __( 'Skipped', 'filereducer-image-optimizer' )]].map(function (f) {
        return '<button type="button" class="fr-filter' + (H.filter === f[0] ? ' is-active' : '') + '" data-act="histFilter" data-arg="' + f[0] + '">' + f[1] + '<small class="fr-num">' + (n[f[0]] || 0) + '</small></button>';
      }).join('') + '</div></div><div class="fr-card fr-card--scroll">';
    if (!H.rows) return h + '<div class="fr-empty"><span class="fr-spinner fr-spinner--lg"></span></div></div></div>';
    h += '<table class="fr-table fr-hist"><thead><tr><th>' + __( 'Image', 'filereducer-image-optimizer' ) + '</th><th>' + __( 'Status', 'filereducer-image-optimizer' ) + '</th><th>' + __( 'Size', 'filereducer-image-optimizer' ) + '</th><th>' + __( 'When', 'filereducer-image-optimizer' ) + '</th><th>' + __( 'Job', 'filereducer-image-optimizer' ) + '</th><th></th></tr></thead><tbody>';
    H.rows.forEach(function (r) {
      var e = FR.ext(r.name), ok = r.status === 'optimized', p = ok ? FR.pct(r.orig, r.opt) : 0, b = FR.S.busy['row' + r.attachment];
      h += '<tr><td class="fr-hist-file"><div class="fr-row fr-hist-file-row"><span class="fr-ext fr-ext--md ' + FR.extCls(e) + '">' + esc(e) + '</span><span class="fr-hist-name" title="' + esc(r.name) + '">' + esc(r.name) + '</span></div></td>' +
        '<td class="fr-hist-status" data-label="' + esc(__( 'Status', 'filereducer-image-optimizer' )) + '"><span class="fr-hist-val"><span class="fr-status ' + pill[r.status] + '" style="height:24px;border-radius:7px"><span class="fr-dot"></span>' + label[r.status] + '</span>' + (r.error ? '<span class="fr-fine fr-hist-error">' + esc(r.error) + '</span>' : '') + '</span></td>' +
        '<td class="fr-hist-size" data-label="' + esc(__( 'Size', 'filereducer-image-optimizer' )) + '"><span class="fr-hist-val fr-hist-size-val"><span class="fr-num">' + FR.fmt(r.orig) + ' <span style="color:var(--fr-text-3)">→</span> <span class="fr-strong">' + (ok ? FR.fmt(r.opt) : '—') + '</span></span><span class="fr-hist-save"><span class="fr-mini-bar"><span style="width:' + p + '%"></span></span><span class="fr-num">' + (ok ? p + '%' : '—') + '</span></span></span></td>' +
        '<td class="fr-hist-when" data-label="' + esc(__( 'When', 'filereducer-image-optimizer' )) + '"><span class="fr-hist-val fr-hist-when-val"><span class="fr-num">' + esc(FR.dateTime(r.time)) + '</span><span class="fr-fine">' + esc(FR.sourceLabel(r.source)) + '</span></span></td>' +
        '<td class="fr-hist-job" data-label="' + esc(__( 'Job', 'filereducer-image-optimizer' )) + '"><span class="fr-job" title="' + esc(r.job) + '">' + esc(r.job) + '</span></td><td class="fr-hist-act">' +
        (r.can_retry ? btn('retry', b ? '<span class="fr-spinner"></span>' + __( 'Retrying…', 'filereducer-image-optimizer' ) : __( 'Retry', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--xs fr-btn--outline-accent' + (b ? ' is-loading' : ''), r.attachment, b ? ' disabled aria-busy="true"' : '') : '') +
        (r.can_restore ? btn('restore', b ? '<span class="fr-spinner"></span>' + __( 'Restoring…', 'filereducer-image-optimizer' ) : __( 'Restore', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--xs fr-btn--outline-accent' + (b ? ' is-loading' : ''), r.attachment, b ? ' disabled aria-busy="true"' : '') : '') + '</td></tr>';
    });
    h += '</tbody></table>';
    if (!H.rows.length) h += '<p class="fr-body" style="padding:40px 24px;text-align:center">' + __( 'Nothing here yet.', 'filereducer-image-optimizer' ) + '</p>';
    else h += histPager(H);
    return h + '</div></div>';
  };

  function histPager(H) {
    var pages = H.pages || 1, cur = H.page || 1;
    if (pages < 2) return '';
    var start = Math.max(1, cur - 2), end = Math.min(pages, start + 4);
    start = Math.max(1, end - 4);
    var nums = '';
    for (var i = start; i <= end; i++) {
      nums += '<button type="button" class="fr-pager-num' + (i === cur ? ' is-active' : '') + '" data-act="histPage" data-arg="' + i + '">' + i + '</button>';
    }
    return '<div class="fr-pager"><button type="button" class="fr-pager-nav" data-act="histPage" data-arg="prev"' + (cur <= 1 ? ' disabled' : '') + '>' + __( 'Previous', 'filereducer-image-optimizer' ) + '</button>' + nums + '<button type="button" class="fr-pager-nav" data-act="histPage" data-arg="next"' + (cur >= pages ? ' disabled' : '') + '>' + __( 'Next', 'filereducer-image-optimizer' ) + '</button></div>';
  }
})();
