/* Idle sign-out on every signed-in page (footer.php; partials/session.php and session_ping.php on the server).
   - Typing, clicking, scrolling and reading in a preview frame count as use: the server is told, at most once a minute.
   - Shortly before the limit the page asks "Are you still there?"; any answer keeps the session.
   - After a sign-out the page stays as it is, so that nothing typed is lost.
   A page nobody touches never renews the session: it only asks how long is left. */
(function () {
  'use strict';
  var me = document.currentScript;
  var LIMIT = (parseInt(me && me.dataset.limit, 10) || 900) * 1000;
  var DMS = !!(me && me.dataset.dms);
  var WARN = Math.min(120000, LIMIT / 5);     // ask this long before the end
  var RENEW = Math.min(60000, LIMIT / 10);    // tell the server about use at most this often
  var EVERY = Math.min(5000, LIMIT / 60);     // look at the clock this often (a timer for the whole wait would stop while a laptop sleeps)
  var renewed = Date.now(), nextAsk = renewed + LIMIT - WARN, used = false, busy = false, ended = false;
  var warnDlg = null, endDlg = null;

  function make(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { if (k === 'text') n.textContent = attrs[k]; else n.setAttribute(k, attrs[k]); });
    (kids || []).forEach(function (c) { n.appendChild(c); });
    return n;
  }
  function dialog(id, title, text, buttons) {
    var d = make('dialog', { 'class': 'xl-dialog', id: id, role: 'alertdialog', 'aria-labelledby': id + '-h', 'aria-describedby': id + '-text' }, [
      make('h2', { 'class': 'xl-dialog__h', id: id + '-h', text: title }), make('p', { id: id + '-text', text: text }),
      make('div', { 'class': 'xl-dialog__actions' }, buttons)]);
    // Chrome may close the dialog underneath as well when Escape closes one that a timer opened
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); d.close(); } });
    document.body.appendChild(d);
    return d;
  }

  function warn() {
    if (!warnDlg) {
      var stay = make('button', { type: 'button', 'class': 'btn btn--primary', text: 'Stay signed in' });
      warnDlg = dialog('idle-warn', 'Are you still there?', 'You will be signed out soon because nothing has happened here for a while.', [stay]);
      stay.addEventListener('click', function () { warnDlg.close(); });
      warnDlg.addEventListener('close', function () { if (warnDlg.dataset.auto) delete warnDlg.dataset.auto; else ask(true); });
    }
    if (!warnDlg.open) warnDlg.showModal();
  }
  function unwarn() { if (warnDlg && warnDlg.open) { warnDlg.dataset.auto = '1'; warnDlg.close(); } }

  function end() {
    if (!ended) {
      ended = true;
      unwarn();
      // the DMS page has its own message (assets/dms.js) and cancels this event
      if (!document.dispatchEvent(new CustomEvent('portal:session-ended', { cancelable: true }))) return;
    }
    if (!endDlg) {
      var stay = make('button', { type: 'button', 'class': 'btn btn--secondary', text: 'Stay on this page' });
      endDlg = dialog('idle-ended', 'Your session ended', 'You are signed out: nothing happened here for a while, or you signed out in another tab. What you typed is still on this page: copy it before you sign in again.',
        [stay, make('a', { 'class': 'btn btn--primary', href: 'login.php', text: 'Sign in again' })]);
      stay.addEventListener('click', function () { endDlg.close(); });
    }
    if (!endDlg.open) endDlg.showModal();
  }

  /* active: the person did something. Without it the server only says how long is left. */
  function ask(active) {
    if (busy || ended) { if (active) used = true; return; }
    busy = true;
    if (active) { used = false; renewed = Date.now(); }
    var ctl = new AbortController(), t = setTimeout(function () { ctl.abort(); }, 20000);
    fetch('session_ping.php?' + (DMS ? 'dms=1&' : '') + (active ? 'active=1' : ''), { credentials: 'same-origin', cache: 'no-store', signal: ctl.signal })
      .then(function (r) {
        if (r.status === 401) { end(); return; }
        if (!r.ok) throw new Error('status ' + r.status);
        return r.json().then(function (j) {
          var left = Number(j.idle_left) * 1000;
          if (left > WARN) { unwarn(); nextAsk = Date.now() + left - WARN; }
          else { nextAsk = Date.now() + Math.min(15000, left + 1000); if (!used) warn(); }
        });
      })
      .catch(function () {   // no connection or a server error: again in 15 seconds, not at every key or scroll
        if (active) { used = true; renewed = Date.now() + 15000 - RENEW; }
        nextAsk = Date.now() + 15000;
      })
      .then(function () { clearTimeout(t); busy = false; });
  }
  function use() {
    if (ended) return;
    used = true;
    if (Date.now() - renewed > RENEW) ask(true);
  }

  // 'input' as well: dictation and some phone and Hindi keyboards write without any key event
  ['pointerdown', 'keydown', 'wheel', 'touchmove', 'input'].forEach(function (t) {
    document.addEventListener(t, function (e) { if (e.isTrusted) use(); }, { passive: true, capture: true });
  });
  // moving into or clicking in a preview frame: the only sign of life that reaches this page from there
  document.addEventListener('pointerover', function (e) { if (e.target && e.target.tagName === 'IFRAME') use(); }, { passive: true, capture: true });
  window.addEventListener('blur', function () { if (document.activeElement && document.activeElement.tagName === 'IFRAME') use(); });
  // back on this tab, or on this page with the Back button: the session may be about to end, or have ended
  document.addEventListener('visibilitychange', function () { if (!document.hidden) ask(false); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) ask(false); });
  // after the sign-out a form would only lead to the sign-in page, without what was typed
  document.addEventListener('submit', function (e) {
    if (ended && (e.target.getAttribute('method') || '').toLowerCase() === 'post' && !e.target.querySelector('[data-signout]')) { e.preventDefault(); e.stopPropagation(); end(); }
  }, true);
  setInterval(function () {
    if (ended || busy) return;
    if (used && Date.now() - renewed > RENEW) ask(true);
    else if (Date.now() >= nextAsk) ask(used);
  }, EVERY);
})();
