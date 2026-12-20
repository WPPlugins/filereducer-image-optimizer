/* FileReducer admin — Settings, Account views and modals. */
(function () {
  'use strict';
  var FR = window.FileReducer, esc = FR.esc, V = (FR.views = FR.views || {}), btn = FR.btn;
  var __ = wp.i18n.__;
  var sprintf = wp.i18n.sprintf;

  function loadBtn(act, idle, busyText, cls, on, alsoOff) {
    var lock = !!on || !!alsoOff;
    return btn(act, on ? '<span class="fr-spinner"></span>' + busyText : idle, (cls || 'fr-btn--primary') + (on ? ' is-loading' : ''), null, lock ? ' disabled aria-busy="' + (on ? 'true' : 'false') + '"' : '');
  }

  function group(title, sub, inner, sticky) {
    return '<div class="fr-settings-group"><div class="fr-settings-label"' + (sticky === false ? ' style="position:static"' : '') + '><b>' + title + '</b><span>' + sub + '</span></div>' +
      '<section class="fr-card fr-divided">' + inner + '</section></div>';
  }
  function row(title, desc, control) {
    return '<div class="fr-setting"><div class="fr-setting-text"><span class="fr-setting-title">' + title + '</span><span class="fr-setting-desc">' + desc + '</span></div>' + control + '</div>';
  }

  /* ---------- Settings ---------- */
  V.settings = function (c) {
    var S = FR.S, d = S.d, st = d.settings;
    var h = '<div class="fr-stack"><div class="fr-stack-sm"><h2 class="fr-page-title">' + __( 'Settings', 'filereducer-image-optimizer' ) + '</h2><span class="fr-page-sub">' + __( 'Changes are saved as soon as you make them.', 'filereducer-image-optimizer' ) + '</span></div><div class="fr-settings">';
    h += group(__( 'Compression', 'filereducer-image-optimizer' ), __( 'How images are processed.', 'filereducer-image-optimizer' ),
      row(__( 'Optimize new uploads automatically', 'filereducer-image-optimizer' ), sprintf( __( 'Runs in the background a few seconds after upload, once this site is connected. One credit covers %s MB of images.', 'filereducer-image-optimizer' ), FR.num(c.creditMb) ), FR.switchBtn('auto', st.auto)) +
      '<div class="fr-setting fr-setting--col"><span class="fr-setting-title">' + __( 'Compression level', 'filereducer-image-optimizer' ) + '</span><div class="fr-options" role="radiogroup">' + FR.PRESETS.map(function (p) {
        var on = (st.preset || 'balanced') === p[0];
        return '<button type="button" role="radio" aria-checked="' + on + '" class="fr-option' + (on ? ' is-active' : '') + '" data-act="preset" data-arg="' + p[0] + '"><span class="fr-radio"></span><span class="fr-option-body"><span class="fr-option-title"><b>' + p[1] + '</b><small class="fr-num">' + sprintf( __( '~%s smaller', 'filereducer-image-optimizer' ), p[3] ) + '</small></span><span class="fr-option-desc">' + p[2] + '</span></span></button>';
      }).join('') + '</div></div>');
    h += group(__( 'Files', 'filereducer-image-optimizer' ), __( 'Where the compressed file is used.', 'filereducer-image-optimizer' ),
      row(__( 'Convert to WebP', 'filereducer-image-optimizer' ) + '<span class="fr-tag fr-tag--ok">' + __( '~20% extra savings', 'filereducer-image-optimizer' ) + '</span>', st.webp ? __( 'A .webp copy is created for each JPG and PNG and served to browsers that support it. Originals stay as the fallback.', 'filereducer-image-optimizer' ) : __( 'Images keep their original format (JPG stays JPG, PNG stays PNG).', 'filereducer-image-optimizer' ), FR.switchBtn('webp', st.webp)) +
      row(__( 'Use compressed URLs', 'filereducer-image-optimizer' ), __( 'Pages and the Media Library load the compressed copy. The original stays in the uploads folder, and turning this off points everything back at it.', 'filereducer-image-optimizer' ), FR.switchBtn('serve', st.serve !== false)));
    var keyStatus = c.connected ? (d.const_key ? __( 'Defined in wp-config.php (FILEREDUCER_API_KEY).', 'filereducer-image-optimizer' ) : sprintf( __( 'Connected%1$s. Manage or revoke it from the Account tab.', 'filereducer-image-optimizer' ), d.email ? ' ' + sprintf( __( 'to %s', 'filereducer-image-optimizer' ), esc(d.email) ) : '' )) : c.guest ? sprintf( __( 'An older guest key is still stored for %s. The plugin does not create guest users. Remove it, then connect an account.', 'filereducer-image-optimizer' ), esc(d.site) ) : __( 'Not started. The plugin makes no external requests yet.', 'filereducer-image-optimizer' );
    h += group(__( 'Data & privacy', 'filereducer-image-optimizer' ), __( 'FileReducer is an external service. This is everything the plugin sends.', 'filereducer-image-optimizer' ),
      '<div class="fr-setting fr-setting--col">' + FR.privacyList() + '<span class="fr-fine">' + sprintf( __( 'By starting, you agree to the %1$s and %2$s.', 'filereducer-image-optimizer' ), '<a href="' + esc(d.links.terms) + '" target="_blank" rel="noopener">' + __( 'Terms of Service', 'filereducer-image-optimizer' ) + '</a>', '<a href="' + esc(d.links.privacy) + '" target="_blank" rel="noopener">' + __( 'Privacy Policy', 'filereducer-image-optimizer' ) + '</a>' ) + '</span></div>' +
      row(__( 'Delete plugin data on uninstall', 'filereducer-image-optimizer' ), __( 'Removes settings, history and the API key. Optimized images and the original files are kept.', 'filereducer-image-optimizer' ), FR.switchBtn('cleanup', st.cleanup)) +
      row(__( 'API key', 'filereducer-image-optimizer' ), keyStatus, c.guest ? '<button type="button" class="fr-link fr-link--danger' + (S.busy.guest ? ' is-loading' : '') + '" data-act="removeGuest"' + (S.busy.guest ? ' disabled aria-busy="true"' : '') + '>' + (S.busy.guest ? '<span class="fr-spinner"></span>' + __( 'Removing…', 'filereducer-image-optimizer' ) : __( 'Remove old guest key', 'filereducer-image-optimizer' )) + '</button>' : ''));
    var D = S.diag;
    var diag = '<div class="fr-between" style="padding:20px 24px"><span class="fr-setting-title">' + __( 'Connection diagnostics', 'filereducer-image-optimizer' ) + '</span>' +
      (D.st === 'running' ? '<span class="fr-row" style="font-size:12.5px;font-weight:700;color:var(--fr-accent-text)"><span class="fr-spinner"></span>' + __( 'Checking…', 'filereducer-image-optimizer' ) + '</span>' : btn('runDiag', D.st === 'done' ? __( 'Run again', 'filereducer-image-optimizer' ) : __( 'Run diagnostics', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--sm')) + '</div>';
    if (D.st === 'done') diag += '<div class="fr-diag">' + D.rows.map(function (r) { return '<div><span class="k">' + esc(r.k) + '</span><span class="v ' + (r.ok === true ? 'fr-ok-text' : r.ok === false ? 'fr-danger-text' : '') + '">' + esc(r.v) + '</span></div>'; }).join('') + '</div>';
    h += '<div class="fr-settings-group"><div class="fr-settings-label" style="position:static"><b>' + __( 'Diagnostics', 'filereducer-image-optimizer' ) + '</b><span>' + __( 'Checks the API, this server and WordPress.', 'filereducer-image-optimizer' ) + '</span></div><section class="fr-card fr-card--flush">' + diag + '</section></div>';
    h += '</div></div>';
    return h;
  };

  /* ---------- Account ---------- */
  V.account = function (c) {
    var d = FR.S.d;
    var h = '<div class="fr-stack"><div class="fr-stack-sm"><h2 class="fr-page-title">' + __( 'Account & credits', 'filereducer-image-optimizer' ) + '</h2><span class="fr-page-sub">' + __( 'Limits come from your FileReducer plan. Credits are deducted on FileReducer servers.', 'filereducer-image-optimizer' ) + '</span></div>';
    if (!c.connected) {
      h += '<section class="fr-card fr-card--pad fr-stack" style="gap:20px;max-width:760px"><div class="fr-stack-sm" style="gap:8px"><h3 class="fr-h3">' + __( 'Connect FileReducer', 'filereducer-image-optimizer' ) + '</h3><p class="fr-body">' + __( 'You’ll approve this site in your FileReducer account. A key limited to this site is created — revoke it any time. No password is stored here.', 'filereducer-image-optimizer' ) + '</p></div>';
      if (c.guest) h += '<div class="fr-inset fr-inset--fill" style="gap:8px"><div class="fr-between"><span class="fr-small" style="font-weight:700">' + __( 'Old guest key', 'filereducer-image-optimizer' ) + '</span><strong class="fr-num" style="font-size:13px;font-weight:800">' + sprintf( __( '%1$s of %2$s left', 'filereducer-image-optimizer' ), c.remLabel, c.limitLabel ) + '</strong></div><span class="fr-progress fr-progress--outlined"><span class="' + c.barCls + '" style="width:' + c.leftPct + '"></span></span></div>';
      h += '<div class="fr-row" style="gap:12px">' + btn('openConnect', __( 'Connect account', 'filereducer-image-optimizer' )) + '<span class="fr-small">' + __( 'New here?', 'filereducer-image-optimizer' ) + ' <button type="button" class="fr-link" data-act="openSignup">' + __( 'Create a free account', 'filereducer-image-optimizer' ) + '</button> — ' + sprintf( __( 'Includes %s.', 'filereducer-image-optimizer' ), c.perMonth('free') ) + '</span></div>' +
        '<div class="fr-sep-top" style="padding-top:16px"><button type="button" class="fr-link fr-link--muted" data-act="openKey">' + FR.icon.key + __( 'Use an API key instead', 'filereducer-image-optimizer' ) + '</button><span class="fr-fine"> · ' + __( 'for agencies, staging sites or blocked popups', 'filereducer-image-optimizer' ) + '</span></div></section></div>';
      return h;
    }
    var email = d.email || __( 'Connected account', 'filereducer-image-optimizer' ), since = d.since ? sprintf( __( 'Since %s', 'filereducer-image-optimizer' ), FR.date(d.since, true) ) : '';
    var left = '<section class="fr-card fr-card--pad fr-stack"><div class="fr-between"><div class="fr-row" style="gap:12px;flex-wrap:nowrap;min-width:0"><span class="fr-avatar">' + esc((email[0] || 'A').toUpperCase()) + '</span><div class="fr-stack-sm" style="gap:2px;min-width:0"><span style="font-size:14px;font-weight:800;overflow:hidden;text-overflow:ellipsis">' + esc(email) + '</span><span class="fr-fine" style="font-weight:600">' + esc(since) + '</span></div></div>' +
      (d.revoked ? '<span class="fr-status fr-status--danger fr-status--round"><span class="fr-dot"></span>' + __( 'Not authorized', 'filereducer-image-optimizer' ) + '</span>' : '<span class="fr-status fr-status--ok fr-status--round"><span class="fr-dot"></span>' + __( 'Connected', 'filereducer-image-optimizer' ) + '</span>') + '</div>' +
      '<dl class="fr-dl"><dt>' + __( 'Site', 'filereducer-image-optimizer' ) + '</dt><dd>' + esc(d.site) + '</dd><dt>' + (c.packOnly ? __( 'Credits', 'filereducer-image-optimizer' ) : __( 'Plan', 'filereducer-image-optimizer' )) + '</dt><dd>' + esc(c.planName) + (c.hasPack ? ' + ' + __( 'Credits', 'filereducer-image-optimizer' ) : '') + (c.cycle ? ' · ' + esc(c.cycle) : '') + '</dd><dt>' + (c.packOnly ? __( 'Pack', 'filereducer-image-optimizer' ) : __( 'Renews', 'filereducer-image-optimizer' )) + '</dt><dd>' + esc(c.renewFull) + '</dd></dl>' +
      '<div class="fr-row">' + btn('manage', __( 'Manage account ↗', 'filereducer-image-optimizer' ), 'fr-btn--secondary') + btn('openUpgrade', __( 'Change plan', 'filereducer-image-optimizer' ), 'fr-btn--secondary') + btn('refreshCredits', FR.S.busy.refresh ? '<span class="fr-spinner"></span>' + __( 'Refreshing…', 'filereducer-image-optimizer' ) : __( 'Refresh', 'filereducer-image-optimizer' ), 'fr-btn--secondary' + (FR.S.busy.refresh ? ' is-loading' : ''), null, FR.S.busy.refresh ? ' disabled aria-busy="true"' : '') + '</div><div class="fr-push fr-sep-top">';
    if (d.const_key) left += '<span class="fr-fine">' + __( 'This key is defined in wp-config.php. Remove FILEREDUCER_API_KEY there to disconnect.', 'filereducer-image-optimizer' ) + '</span>';
    else if (d.revoked) left += btn('openReconnect', __( 'Reconnect', 'filereducer-image-optimizer' ), 'fr-btn--danger fr-btn--sm');
    else if (!FR.S.confirm) left += '<button type="button" class="fr-link fr-link--danger" data-act="askDisconnect">' + __( 'Disconnect this site', 'filereducer-image-optimizer' ) + '</button>';
    else left += '<div class="fr-box fr-box--danger fr-stack-md"><span style="font-size:13px;font-weight:700">' + __( 'Disconnect? Optimized images and backups stay on this site; optimization stops.', 'filereducer-image-optimizer' ) + '</span><div class="fr-row">' + loadBtn('disconnect', __( 'Disconnect', 'filereducer-image-optimizer' ), __( 'Disconnecting…', 'filereducer-image-optimizer' ), 'fr-btn--danger fr-btn--sm', FR.S.busy.disconnect) + btn('cancelDisconnect', __( 'Cancel', 'filereducer-image-optimizer' ), 'fr-btn--secondary fr-btn--sm', null, FR.S.busy.disconnect ? ' disabled' : '') + '</div></div>';
    left += '</div></section>';
    var right = '<section class="fr-card-dark"><span class="fr-eyebrow">' + __( 'Credits', 'filereducer-image-optimizer' ) + '</span><div class="fr-row" style="align-items:baseline"><span class="fr-dark-big fr-dark-big--xl fr-num">' + c.remLabel + '</span><span class="fr-dark-muted" style="font-size:13px;font-weight:700">' + __( 'credits left', 'filereducer-image-optimizer' ) + '</span></div>' +
      '<span class="fr-progress fr-progress--dark"><span class="' + c.darkBarCls + '" style="width:' + c.leftPct + '"></span></span><span class="fr-dark-muted">' + esc(c.packOnly ? __( 'Credit pack', 'filereducer-image-optimizer' ) : sprintf( __( '%s plan', 'filereducer-image-optimizer' ), c.planName ) + (c.hasPack ? ' + ' + __( 'credits', 'filereducer-image-optimizer' ) : '')) + ' · ' + sprintf( __( '%1$s of %2$s left', 'filereducer-image-optimizer' ), c.remLabel, c.limitLabel ) + (c.stale ? ' · ' + __( 'last known', 'filereducer-image-optimizer' ) : '') + '</span>' +
      '<dl class="fr-dl"><dt>' + __( 'Bulk optimization', 'filereducer-image-optimizer' ) + '</dt><dd>' + (c.bulkAllowed ? __( 'Included', 'filereducer-image-optimizer' ) : __( 'Not on this plan', 'filereducer-image-optimizer' )) + '</dd><dt>' + __( 'Max file size', 'filereducer-image-optimizer' ) + '</dt><dd>' + esc(c.maxFile) + '</dd><dt>' + __( 'API access', 'filereducer-image-optimizer' ) + '</dt><dd>' + (c.apiAllowed ? __( 'Included', 'filereducer-image-optimizer' ) : __( 'Not on this plan', 'filereducer-image-optimizer' )) + '</dd><dt>' + __( 'Backup & restore', 'filereducer-image-optimizer' ) + '</dt><dd>' + esc(c.backupFeature) + '</dd></dl></section>';
    return h + '<div class="fr-grid-2">' + left + right + '</div></div>';
  };

  /* ---------- Modals ---------- */
  V.modal = function (c) {
    var S = FR.S, d = S.d, m = S.modal, logo = '<img src="' + esc(window.FileReducerBoot.logo) + '" alt="FileReducer">';
    var wrap = function (inner, cls) { return '<div class="fr-modal-backdrop"><div class="fr-modal ' + (cls || '') + '" role="dialog" aria-modal="true">' + inner + '</div></div>'; };

    if (m === 'connect') {
      var signup = S.connectMode === 'signup';
      var accountHost = (d.links.account || 'https://app.filereducer.com').replace(/^https?:\/\//, '').replace(/\/$/, '');
      return wrap('<div class="fr-modal-url">' + FR.icon.lock + esc(accountHost) + '/connect</div><div class="fr-modal-body">' +
        '<img src="' + esc(window.FileReducerBoot.logo) + '" alt="FileReducer" style="width:40px;height:40px;display:block">' +
        '<h2 class="fr-modal-title">' + (signup ? __( 'Create your free account', 'filereducer-image-optimizer' ) : sprintf( __( 'Allow %s to use FileReducer?', 'filereducer-image-optimizer' ), esc(d.site) )) + '</h2>' +
        (signup ? '<p class="fr-body" style="font-size:13px">' + sprintf( __( 'Get %1$s for %2$s. You’ll finish signup on filereducer.com and come straight back here.', 'filereducer-image-optimizer' ), '<strong style="color:var(--fr-accent-text);font-weight:800">' + c.perMonth('free') + '</strong>', esc(d.site) ) + '</p>' : '') +
        '<ul class="fr-checklist fr-checklist--tight"><li>' + FR.icon.check() + __( 'Optimize images using your account credits', 'filereducer-image-optimizer' ) + '</li><li>' + FR.icon.check() + __( 'Read your plan and credit balance', 'filereducer-image-optimizer' ) + '</li><li>' + FR.icon.x(14, 'var(--fr-text-3)') + __( 'No access to your other files or billing', 'filereducer-image-optimizer' ) + '</li></ul>' +
        '<p class="fr-fine">' + (signup ? __( 'Already have an account?', 'filereducer-image-optimizer' ) + ' <button type="button" class="fr-link" style="font-size:12px" data-act="openConnect">' + __( 'Sign in instead', 'filereducer-image-optimizer' ) + '</button>' : __( 'New to FileReducer?', 'filereducer-image-optimizer' ) + ' <button type="button" class="fr-link" style="font-size:12px" data-act="openSignup">' + __( 'Create a free account', 'filereducer-image-optimizer' ) + '</button>') + '</p>' +
        '<div class="fr-between" style="padding-top:4px"><button type="button" class="fr-link fr-link--muted" data-act="openKey">' + __( 'Use API key instead', 'filereducer-image-optimizer' ) + '</button><div class="fr-row">' + btn('closeModal', __( 'Cancel', 'filereducer-image-optimizer' ), 'fr-btn--secondary') +
        loadBtn('continueConnect', signup ? __( 'Continue to sign up', 'filereducer-image-optimizer' ) : __( 'Continue to approve', 'filereducer-image-optimizer' ), __( 'Opening…', 'filereducer-image-optimizer' ), 'fr-btn--primary', S.busy.connect) + '</div></div></div>', 'fr-modal--sm');
    }
    if (m === 'reconnect') {
      var accountHost = (d.links.account || 'https://app.filereducer.com').replace(/^https?:\/\//, '').replace(/\/$/, '');
      return wrap('<div class="fr-modal-url">' + FR.icon.lock + esc(accountHost) + '/connect</div><div class="fr-modal-body">' +
        '<img src="' + esc(window.FileReducerBoot.logo) + '" alt="FileReducer" style="width:40px;height:40px;display:block">' +
        '<h2 class="fr-modal-title">' + sprintf( __( 'Reconnect %s', 'filereducer-image-optimizer' ), esc(d.site) ) + '</h2>' +
        '<p class="fr-body" style="font-size:13px">' + __( 'This site is no longer authorized. The API key was removed or stopped working. Approve it again and optimization resumes. Images already optimized stay as they are.', 'filereducer-image-optimizer' ) + '</p>' +
        '<ul class="fr-checklist fr-checklist--tight"><li>' + FR.icon.check() + __( 'Creates a new key for this site only', 'filereducer-image-optimizer' ) + '</li><li>' + FR.icon.check() + __( 'Restores your plan and credits', 'filereducer-image-optimizer' ) + '</li><li>' + FR.icon.x(14, 'var(--fr-text-3)') + __( 'No access to your other files or billing', 'filereducer-image-optimizer' ) + '</li></ul>' +
        '<div class="fr-between" style="padding-top:4px"><button type="button" class="fr-link fr-link--muted" data-act="openKey">' + __( 'Use an API key instead', 'filereducer-image-optimizer' ) + '</button><div class="fr-row">' + btn('closeModal', __( 'Cancel', 'filereducer-image-optimizer' ), 'fr-btn--secondary') +
        loadBtn('continueConnect', __( 'Reconnect', 'filereducer-image-optimizer' ), __( 'Opening…', 'filereducer-image-optimizer' ), 'fr-btn--danger', S.busy.connect) + '</div></div></div>', 'fr-modal--sm');
    }
    if (m === 'key') {
      var valid = /^fr_(live|test)_[A-Za-z0-9_-]{16,}$/.test(S.keyVal.trim()), showFmt = S.keyVal.trim().length > 8 && !valid;
      return wrap('<div class="fr-modal-body"><div class="fr-stack-sm"><h2 class="fr-modal-title">' + __( 'Connect with an API key', 'filereducer-image-optimizer' ) + '</h2><p class="fr-body" style="font-size:13px">' + sprintf( __( 'Copy a key from %s and paste it below.', 'filereducer-image-optimizer' ), '<a href="' + esc(d.links.apikeys) + '" target="_blank" rel="noopener">' + __( 'Account → API Keys', 'filereducer-image-optimizer' ) + '</a>' ) + '</p></div>' +
        '<label class="fr-field"><span>' + __( 'API key', 'filereducer-image-optimizer' ) + '</span><input class="fr-input fr-input--mono" data-input="key" placeholder="fr_live_…" spellcheck="false" autocomplete="off" value="' + esc(S.keyVal) + '"></label>' +
        (showFmt ? '<span class="fr-danger-text" style="margin-top:-8px;font-size:12px;font-weight:600">' + __( 'Keys start with fr_live_ and the secret from API Keys.', 'filereducer-image-optimizer' ) + '</span>' : '') +
        (S.keyErr ? '<span class="fr-danger-text" style="margin-top:-8px;font-size:12px;font-weight:600">' + esc(S.keyErr) + '</span>' : '') +
        '<div class="fr-between" style="padding-top:4px"><button type="button" class="fr-link" data-act="' + (S.reconnecting ? 'openReconnect' : 'openConnect') + '">' + (S.reconnecting ? __( 'Reconnect with one click instead', 'filereducer-image-optimizer' ) : __( 'Connect with one click instead', 'filereducer-image-optimizer' )) + '</button><div class="fr-row">' + btn('closeModal', __( 'Cancel', 'filereducer-image-optimizer' ), 'fr-btn--secondary') +
        loadBtn('submitKey', __( 'Verify & connect', 'filereducer-image-optimizer' ), __( 'Verifying…', 'filereducer-image-optimizer' ), 'fr-btn--primary', S.busy.key, !valid) + '</div></div></div>', 'fr-modal--sm');
    }
    if (m === 'upgrade') {
      var sel = c.upSel, isPack = sel.indexOf('pack:') === 0;
      var money = function (n) { n = +n || 0; return '$' + (n % 1 ? n.toFixed(2) : String(n)); };
      var picked = null;
      (isPack ? c.packs : c.offers).forEach(function (p) { if ((isPack ? 'pack:' + p.id : 'plan:' + p.slug) === sel) picked = p; });
      var body = picked
        ? (isPack
          ? sprintf( __( 'Get %1$s for %2$s once — valid for 12 months.', 'filereducer-image-optimizer' ), '<strong class="fr-strong" style="font-weight:800">' + esc(picked.name) + '</strong>', '<strong class="fr-strong fr-num" style="font-weight:800">' + sprintf( __( '%s credits', 'filereducer-image-optimizer' ), FR.num(picked.credits) ) + '</strong>' )
          : sprintf( __( 'Go %1$s for %2$s a month.', 'filereducer-image-optimizer' ), '<strong class="fr-strong" style="font-weight:800">' + esc(picked.name) + '</strong>', '<strong class="fr-strong fr-num" style="font-weight:800">' + sprintf( __( '%s credits', 'filereducer-image-optimizer' ), FR.num(picked.credits) ) + '</strong>' ))
        : esc(c.up.body);
      var choice = function (id, name, meta, price, unit, tag) {
        var on = sel === id;
        return '<button type="button" class="fr-choice' + (on ? ' is-active' : '') + '" data-act="pickUp" data-arg="' + esc(id) + '"><span class="fr-choice-main"><span class="fr-radio"></span><span class="fr-stack-sm" style="gap:2px"><span class="fr-choice-name">' + esc(name) + (tag || '') + '</span><span class="fr-choice-meta fr-num">' + meta + '</span></span></span><span class="fr-price"><b class="fr-num">' + price + '</b><small>' + unit + '</small></span></button>';
      };
      var h = '<div class="fr-modal-head">' + logo + '<h2 class="fr-modal-title" style="font-size:18px">' + esc(c.up.title) + '</h2></div><p class="fr-body">' + body + '</p>';
      if (c.offers.length) {
        h += '<div class="fr-stack-sm" style="gap:8px"><div class="fr-between" style="align-items:baseline"><span class="fr-eyebrow">' + __( 'Upgrade your plan', 'filereducer-image-optimizer' ) + '</span><span class="fr-fine" style="font-weight:600">' + __( 'Renews monthly', 'filereducer-image-optimizer' ) + '</span></div><div class="fr-stack-sm">' +
          c.offers.map(function (p, i) { return choice('plan:' + p.slug, p.name, sprintf( __( '%s credits / month', 'filereducer-image-optimizer' ), FR.num(p.credits) ), money(p.price), __( '/mo', 'filereducer-image-optimizer' ), i === 0 ? '<span class="fr-tag fr-tag--accent">' + __( 'Recommended', 'filereducer-image-optimizer' ) + '</span>' : ''); }).join('') + '</div></div>';
      }
      if (c.packs.length) {
        h += '<div class="fr-stack-sm" style="gap:8px"><div class="fr-between" style="align-items:baseline"><span class="fr-eyebrow">' + __( 'Or buy a credit pack', 'filereducer-image-optimizer' ) + '</span><span class="fr-fine" style="font-weight:600">' + __( 'One-time · valid for 12 months', 'filereducer-image-optimizer' ) + '</span></div><div class="fr-stack-sm">' +
          c.packs.map(function (p) { var per = p.credits ? (p.price / p.credits * 1000).toFixed(2) : '0'; return choice('pack:' + p.id, p.name, sprintf( __( '%1$s credits · $%2$s per 1,000', 'filereducer-image-optimizer' ), FR.num(p.credits), per ), money(p.price), __( 'once', 'filereducer-image-optimizer' ), p.popular ? '<span class="fr-tag fr-tag--soft">' + __( 'Popular', 'filereducer-image-optimizer' ) + '</span>' : ''); }).join('') + '</div></div>';
      }
      var cta = !picked ? __( 'Continue', 'filereducer-image-optimizer' ) : isPack ? sprintf( __( 'Buy %1$s · %2$s', 'filereducer-image-optimizer' ), picked.name, money(picked.price) ) : sprintf( __( 'Continue with %1$s · %2$s/mo', 'filereducer-image-optimizer' ), picked.name, money(picked.price) );
      h += '<p class="fr-fine">' + __( 'You will sign in if needed, then pay on the checkout page. After payment you return here.', 'filereducer-image-optimizer' ) + '</p>' +
        '<div class="fr-modal-actions">' + btn(c.up.secondary, esc(c.up.secondaryLabel), 'fr-btn--secondary') + btn('upPrimary', esc(cta), 'fr-btn--primary', null, picked ? '' : ' disabled') + '</div>';
      return wrap(h, 'fr-modal--lg');
    }
    return '';
  };
})();
