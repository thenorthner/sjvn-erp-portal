/* a11y.js: behaviour for the DBIM header (header.php). Plain script, loaded with defer; no dependencies.
   - Accessibility Controls (DBIM 8, Fig 44): a modal dialog with toggle tiles (aria-pressed), Tab kept inside,
     Esc or the X or a click outside closes it and focus goes back to the button that opened it. Preferences are
     kept in localStorage "sjvn-a11y" as {font, dark, invert, sat, links, noimg, cursor, exp} for a year
     (DBIM 7.6.3.1) and applied as html classes + html.style.fontSize (partials/head.php re-applies them on load).
   - Language disclosure (<details>): Esc closes it and returns focus, a click outside closes it.
   - Mega menu: Esc dismisses the open User Manuals panel (GIGW 5.2.20).
   - Below 1024px: the Menu button opens the nav as a sheet; below 900px the search sits behind a button.
   - Sticky offsets: --gh-top on the header, --gh-h and --gh-stuck on <html> (see gov-header.css). */
(function () {
  'use strict';
  var root = document.documentElement;
  var header = document.getElementById('gov-header');
  var KEY = 'sjvn-a11y';
  var YEAR = 365 * 24 * 60 * 60 * 1000;
  var FLAGS = { dark: 'a11y-dark', invert: 'a11y-invert', sat: 'a11y-sat', links: 'a11y-links', noimg: 'a11y-noimg', cursor: 'a11y-cursor' };
  var MIN = 100, MAX = 200, STEP = 25;

  /* ---------------------------------------------------------------- preferences */
  function defaults() { return { font: 100, dark: false, invert: false, sat: false, links: false, noimg: false, cursor: false }; }
  function clampFont(f) { f = Math.round(f / STEP) * STEP; return Math.min(MAX, Math.max(MIN, f)); }
  function load() {
    var p = defaults();
    try {
      var raw = localStorage.getItem(KEY);
      if (!raw) return p;
      var saved = JSON.parse(raw);
      if (!saved || typeof saved !== 'object') return p;
      if (saved.exp && Date.now() > saved.exp) { localStorage.removeItem(KEY); return p; }
      var s = (saved.prefs && typeof saved.prefs === 'object') ? saved.prefs : saved;
      for (var k in FLAGS) { p[k] = !!s[k]; }
      var f = parseFloat(s.font);
      p.font = isFinite(f) ? clampFont(f) : 100;
    } catch (e) { /* storage blocked: defaults */ }
    return p;
  }
  function isDefault(p) {
    if (p.font !== 100) return false;
    for (var k in FLAGS) { if (p[k]) return false; }
    return true;
  }
  function save(p) {
    try {
      if (isDefault(p)) { localStorage.removeItem(KEY); return; }
      localStorage.setItem(KEY, JSON.stringify({
        font: p.font, dark: p.dark, invert: p.invert, sat: p.sat, links: p.links, noimg: p.noimg, cursor: p.cursor,
        exp: Date.now() + YEAR
      }));
    } catch (e) { /* storage blocked: the choice lasts for this page only */ }
  }

  var prefs = load();
  var dlg = document.getElementById('a11y-panel');
  var statusEl = dlg ? dlg.querySelector('[data-a11y-status]') : null;
  /* announcement words, translated by header.php into the page language (data-msg-* on the dialog) */
  function msg(name, fallback) { var v = dlg ? dlg.getAttribute('data-msg-' + name) : null; return v || fallback; }

  function apply() {
    for (var k in FLAGS) { root.classList.toggle(FLAGS[k], !!prefs[k]); }
    root.style.fontSize = prefs.font === 100 ? '' : prefs.font + '%';
    if (!dlg) return;
    dlg.querySelectorAll('[data-a11y]').forEach(function (b) {
      b.setAttribute('aria-pressed', String(!!prefs[b.getAttribute('data-a11y')]));
    });
    var down = dlg.querySelector('[data-a11y-font="down"]');
    var mid = dlg.querySelector('[data-a11y-font="reset"]');
    var up = dlg.querySelector('[data-a11y-font="up"]');
    if (down) { down.setAttribute('aria-pressed', String(prefs.font < 100)); setDisabled(down, prefs.font <= MIN); }
    if (mid) { mid.setAttribute('aria-pressed', String(prefs.font === 100)); }
    if (up) { up.setAttribute('aria-pressed', String(prefs.font > 100)); setDisabled(up, prefs.font >= MAX); }
    var val = dlg.querySelector('[data-a11y-size-val]');
    if (val) { val.textContent = prefs.font + '%'; }
  }
  function setDisabled(el, off) {
    if (off) { el.setAttribute('aria-disabled', 'true'); } else { el.removeAttribute('aria-disabled'); }
  }
  function say(msg) {
    if (!statusEl) return;
    statusEl.textContent = '';
    window.setTimeout(function () { statusEl.textContent = msg; }, 60);
  }
  function tileLabel(b) {
    var s = b.querySelector('span:not(.sr-only)');
    return (s ? s.textContent : b.textContent).trim();
  }

  apply();

  /* ---------------------------------------------------------------- the dialog */
  var opener = null;
  function focusables(box) {
    return Array.prototype.filter.call(
      box.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])'),
      function (el) { return el.offsetWidth > 0 || el.offsetHeight > 0 || el === document.activeElement; }
    );
  }
  function openDialog(btn) {
    if (!dlg) return;
    opener = btn || null;
    if (typeof dlg.showModal === 'function') {
      if (!dlg.open) dlg.showModal();
    } else {
      dlg.setAttribute('open', '');
    }
    document.querySelectorAll('[data-a11y-open]').forEach(function (b) { b.setAttribute('aria-expanded', 'true'); });
    var first = dlg.querySelector('[data-a11y-font="up"]') || focusables(dlg)[0];
    if (first) first.focus();
  }
  function closeDialog() {
    if (!dlg) return;
    if (typeof dlg.close === 'function' && dlg.open) { dlg.close(); } else { dlg.removeAttribute('open'); afterClose(); }
  }
  function afterClose() {
    document.querySelectorAll('[data-a11y-open]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    var back = opener;
    if (!back || !document.contains(back) || (back.offsetWidth === 0 && back.offsetHeight === 0)) {
      back = Array.prototype.find.call(document.querySelectorAll('[data-a11y-open]'), function (b) { return b.offsetWidth > 0; }) || null;
    }
    if (back) back.focus();
    opener = null;
  }

  if (dlg) {
    document.querySelectorAll('[data-a11y-open]').forEach(function (b) {
      b.hidden = false;
      b.setAttribute('aria-expanded', 'false');
      b.addEventListener('click', function () { openDialog(b); });
    });
    dlg.addEventListener('close', afterClose);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeDialog(); });
    dlg.querySelectorAll('[data-a11y-close]').forEach(function (b) { b.addEventListener('click', closeDialog); });
    /* a click on the backdrop (outside the dialog's box) closes it */
    dlg.addEventListener('click', function (e) {
      if (e.target !== dlg) return;
      var r = dlg.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) closeDialog();
    });
    dlg.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeDialog(); return; }
      if (e.key !== 'Tab') return;
      var list = focusables(dlg);
      if (!list.length) return;
      var first = list[0], last = list[list.length - 1];
      if (e.shiftKey && (document.activeElement === first || !dlg.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });

    dlg.querySelectorAll('[data-a11y]').forEach(function (b) {
      b.addEventListener('click', function () {
        var k = b.getAttribute('data-a11y');
        prefs[k] = !prefs[k];
        apply(); save(prefs);
        say(tileLabel(b) + ' ' + (prefs[k] ? msg('on', 'on') : msg('off', 'off')));
      });
    });
    dlg.querySelectorAll('[data-a11y-font]').forEach(function (b) {
      b.addEventListener('click', function () {
        var dir = b.getAttribute('data-a11y-font');
        if (b.getAttribute('aria-disabled') === 'true') { say(msg('size', 'Text size') + ' ' + prefs.font + '%'); return; }
        prefs.font = clampFont(dir === 'up' ? prefs.font + STEP : dir === 'down' ? prefs.font - STEP : 100);
        apply(); save(prefs);
        say(msg('size', 'Text size') + ' ' + prefs.font + '%');
      });
    });
    var reset = dlg.querySelector('[data-a11y-reset]');
    if (reset) {
      reset.addEventListener('click', function () {
        prefs = defaults();
        apply(); save(prefs);
        say(msg('reset', 'All accessibility settings reset'));
      });
    }
  }

  /* another tab changed the settings: follow it */
  window.addEventListener('storage', function (e) {
    if (e.key === KEY) { prefs = load(); apply(); }
  });

  if (!header) return;
  header.classList.add('gh-js');

  /* ---------------------------------------------------------------- language disclosure */
  var lang = header.querySelector('.gov-lang');
  if (lang) {
    var sum = lang.querySelector('summary');
    lang.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && lang.open) { e.preventDefault(); e.stopPropagation(); lang.open = false; if (sum) sum.focus(); }
    });
    document.addEventListener('click', function (e) { if (lang.open && !lang.contains(e.target)) lang.open = false; });
    lang.addEventListener('focusout', function (e) {
      if (lang.open && e.relatedTarget && !lang.contains(e.relatedTarget)) lang.open = false;
    });
  }

  /* ---------------------------------------------------------------- mega menu: Esc dismisses it */
  header.querySelectorAll('.nav__item').forEach(function (item) {
    if (!item.querySelector('.nav__menu')) return;
    item.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape' || header.classList.contains('is-open')) return;
      e.stopPropagation();
      item.classList.add('is-dismissed');
      var link = item.querySelector('.nav__link');
      if (link && item.contains(document.activeElement) && document.activeElement !== link) link.focus();
    });
    item.addEventListener('mouseleave', function () { item.classList.remove('is-dismissed'); });
    item.addEventListener('focusout', function (e) {
      if (!e.relatedTarget || !item.contains(e.relatedTarget)) item.classList.remove('is-dismissed');
    });
    var exp = item.querySelector('.nav__expand');
    if (exp) {
      exp.addEventListener('click', function () {
        var open = !item.classList.contains('is-expanded');
        item.classList.toggle('is-expanded', open);
        exp.setAttribute('aria-expanded', String(open));
      });
    }
  });

  /* ---------------------------------------------------------------- the menu sheet (below 1024px) */
  var toggle = header.querySelector('.gov-menu-toggle');
  var wide = window.matchMedia('(min-width: 1024px)');
  function setSheet(open) {
    if (!toggle) return;
    if (open) {
      var bottom = Math.max(0, Math.round(header.getBoundingClientRect().bottom));
      header.style.setProperty('--gh-sheet-top', bottom + 'px');
    }
    header.classList.toggle('is-open', open);
    document.body.classList.toggle('nav-locked', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('title', open ? (toggle.getAttribute('data-label-close') || 'Close menu') : (toggle.getAttribute('data-label-open') || 'Menu'));
  }
  if (toggle) {
    toggle.hidden = false;
    toggle.addEventListener('click', function () { setSheet(!header.classList.contains('is-open')); });
    var sheet = document.getElementById('gov-nav');
    if (sheet) {
      sheet.addEventListener('click', function (e) {
        if (header.classList.contains('is-open') && e.target.closest && e.target.closest('a[href]')) setSheet(false);
      });
    }
    var onWide = function (e) { if (e.matches) setSheet(false); };
    if (wide.addEventListener) wide.addEventListener('change', onWide); else if (wide.addListener) wide.addListener(onWide);
  }
  document.addEventListener('keydown', function (e) {
    if (dlg && dlg.open) return;
    if (!header.classList.contains('is-open')) return;
    if (e.key === 'Escape') { setSheet(false); if (toggle) toggle.focus(); return; }
    /* the open sheet covers the page: Tab and Shift+Tab stay in the header (identity row + sheet), so focus never
       lands on page content hidden behind it (GIGW 5.2.21; the Menu button or Esc closes the sheet) */
    if (e.key !== 'Tab') return;
    var list = focusables(header);
    if (!list.length) return;
    var first = list[0], last = list[list.length - 1], at = document.activeElement;
    if (!header.contains(at)) { e.preventDefault(); (e.shiftKey ? last : first).focus(); }
    else if (e.shiftKey && at === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && at === last) { e.preventDefault(); first.focus(); }
  });

  /* ---------------------------------------------------------------- the search button (below 900px) */
  var sToggle = header.querySelector('.gov-search-toggle');
  var sInput = document.getElementById('site-q');
  if (sToggle) {
    sToggle.hidden = false;
    sToggle.addEventListener('click', function () {
      var open = !header.classList.contains('is-search-open');
      header.classList.toggle('is-search-open', open);
      sToggle.setAttribute('aria-expanded', String(open));
      if (open && sInput) sInput.focus();
    });
  }

  /* ---------------------------------------------------------------- sticky offsets */
  var idRow = header.querySelector('.gov-id');
  var navRow = header.querySelector('.gov-nav');
  function measure() {
    var h = header.offsetHeight;
    var anchor = wide.matches ? navRow : idRow;
    var off = anchor ? anchor.offsetTop : 0;
    if (off > h) off = 0;
    header.style.setProperty('--gh-top', (-off) + 'px');
    root.style.setProperty('--gh-h', h + 'px');
    root.style.setProperty('--gh-stuck', (h - off) + 'px');
  }
  measure();
  if ('ResizeObserver' in window) { new ResizeObserver(measure).observe(header); }
  window.addEventListener('resize', measure);
  if (document.fonts && document.fonts.ready) { document.fonts.ready.then(measure); }
})();
