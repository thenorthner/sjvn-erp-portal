/* external-links.js: the leave-site notice and new-window labels (GIGW 3.0 5.4.4, 5.2.30; checklist 3.1, 8.4).
   - A click on a link to a host outside the government and SJVN domains opens an accessible dialog
     ("You are being redirected to an external website...") with Continue and Cancel. Inside: the current host,
     *.gov.in, *.nic.in, mygov.in (a Government of India platform), sjvn.co.in and its subdomains, and the
     private intranet addresses (localhost, 10.x, 172.16-31.x, 192.168.x), which are SJVN's own office network.
   - Every link with target="_blank" gets a visually hidden "(opens in a new window)" when its name does not
     already say so, and rel="noopener".
   The dialog markup (#xl-dialog, translated text) is printed by footer.php; without it an English one is built.
   Loaded with defer, no dependencies. Links added later (the manuals library builds rows in JS) are handled too. */
(function () {
  'use strict';
  if (window.__sjvnExternalLinks) return;
  window.__sjvnExternalLinks = true;

  var SAFE_SUFFIXES = ['.gov.in', '.nic.in', '.sjvn.co.in', '.mygov.in'];
  var SAFE_HOSTS = ['gov.in', 'nic.in', 'sjvn.co.in', 'mygov.in', 'localhost'];
  var NEWWIN_RE = /new\s*(window|tab)\b|नई\s*(विंडो|टैब)/i;

  function isPrivateIp(h) {
    var m = /^(\d{1,3})\.(\d{1,3})\.\d{1,3}\.\d{1,3}$/.exec(h);
    if (!m) return h === '[::1]' || h === '::1';
    var a = +m[1], b = +m[2];
    return a === 10 || a === 127 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168);
  }

  function isInternalHost(host) {
    host = String(host || '').toLowerCase().replace(/\.$/, '');
    if (!host || host === location.hostname.toLowerCase()) return true;
    if (SAFE_HOSTS.indexOf(host) !== -1 || isPrivateIp(host) || /\.localhost$|\.test$/.test(host)) return true;
    for (var i = 0; i < SAFE_SUFFIXES.length; i++) {
      var s = SAFE_SUFFIXES[i];
      if (host.length > s.length && host.slice(-s.length) === s) return true;
    }
    return false;
  }

  function externalUrl(a) {
    if (!a || !a.href || a.hasAttribute('download') || a.hasAttribute('data-no-exit-notice')) return null;
    var u;
    try { u = new URL(a.href, location.href); } catch (e) { return null; }
    if (u.protocol !== 'http:' && u.protocol !== 'https:') return null;
    return isInternalHost(u.hostname) ? null : u;
  }

  /* ------------------------------------------------------------ new-window labels */
  var newWinText = '(opens in a new window)';
  function labelNewWindow(a) {
    if (a.__sjvnNw) return;
    a.__sjvnNw = true;
    var rel = (a.getAttribute('rel') || '').split(/\s+/).filter(Boolean);
    if (rel.indexOf('noopener') === -1) { rel.push('noopener'); a.setAttribute('rel', rel.join(' ')); }
    var aria = a.getAttribute('aria-label');
    if (aria !== null) {
      if (!NEWWIN_RE.test(aria)) a.setAttribute('aria-label', aria + ' ' + newWinText);
      return;
    }
    if (NEWWIN_RE.test(a.textContent || '') || NEWWIN_RE.test(a.getAttribute('title') || '')) return;
    var s = document.createElement('span');
    s.className = 'sr-only';
    s.textContent = ' ' + newWinText;
    /* before a trailing icon, so the name reads "Name (opens in a new window)" */
    var last = a.lastElementChild;
    if (last && last.tagName.toLowerCase() === 'svg' && last.getAttribute('aria-hidden') === 'true') a.insertBefore(s, last);
    else a.appendChild(s);
  }
  function scan(root) {
    var list = (root || document).querySelectorAll('a[target="_blank"]');
    for (var i = 0; i < list.length; i++) labelNewWindow(list[i]);
    if (root && root.matches && root.matches('a[target="_blank"]')) labelNewWindow(root);
  }

  /* ------------------------------------------------------------ the dialog */
  var dlg, hostEl, pending = null, returnFocus = null;

  function buildDialog() {
    var d = document.createElement('dialog');
    d.className = 'xl-dialog';
    d.id = 'xl-dialog';
    d.setAttribute('aria-labelledby', 'xl-dialog-h');
    d.setAttribute('aria-describedby', 'xl-dialog-text');
    d.innerHTML =
      '<h2 id="xl-dialog-h" class="xl-dialog__h">You are leaving this website</h2>' +
      '<p id="xl-dialog-text">You are being redirected to an external website. Please note that SJVN Limited cannot be held responsible for external websites content and privacy policies.</p>' +
      '<p class="xl-dialog__dest">Destination: <span data-xl-host></span></p>' +
      '<div class="xl-dialog__actions"><button class="btn btn--secondary" type="button" data-xl-cancel>Cancel</button>' +
      '<button class="btn btn--primary" type="button" data-xl-continue>Continue</button></div>';
    document.body.appendChild(d);
    return d;
  }

  function setupDialog() {
    dlg = document.getElementById('xl-dialog') || buildDialog();
    if (dlg.getAttribute('data-newwin')) newWinText = dlg.getAttribute('data-newwin');
    hostEl = dlg.querySelector('[data-xl-host]');
    var cancel = dlg.querySelector('[data-xl-cancel]');
    var go = dlg.querySelector('[data-xl-continue]');
    cancel.addEventListener('click', function () { closeDialog(false); });
    go.addEventListener('click', function () { closeDialog(true); });
    /* Esc: the native cancel event */
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeDialog(false); });
    /* a click on the backdrop (outside the dialog box) cancels too */
    dlg.addEventListener('click', function (e) {
      if (e.target !== dlg) return;
      var r = dlg.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) closeDialog(false);
    });
  }

  function openDialog(a, url, newWindow) {
    if (!dlg) setupDialog();
    pending = { href: url.href, newWindow: newWindow };
    returnFocus = a;
    if (hostEl) hostEl.textContent = url.hostname;
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
      var go = dlg.querySelector('[data-xl-continue]');
      if (go) go.focus();
    } else {
      /* very old browsers without <dialog>: a plain confirm keeps the notice */
      var text = (dlg.querySelector('#xl-dialog-text') || {}).textContent || '';
      var ok = window.confirm(text + '\n\n' + url.hostname);
      pending = null;
      if (ok) navigate(url.href, newWindow);
    }
  }

  function closeDialog(proceed) {
    var p = pending;
    pending = null;
    if (dlg.open) dlg.close();
    if (proceed && p) { navigate(p.href, p.newWindow); }
    else if (returnFocus && document.contains(returnFocus)) { try { returnFocus.focus(); } catch (e) {} }
    returnFocus = null;
  }

  function navigate(href, newWindow) {
    if (newWindow) {
      window.open(href, '_blank', 'noopener');
    } else {
      location.href = href;
    }
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    var url = externalUrl(a);
    if (!url) return;
    e.preventDefault();
    var newWindow = a.target === '_blank' || e.ctrlKey || e.metaKey || e.shiftKey;
    openDialog(a, url, newWindow);
  });
  /* the middle button opens a new tab without a click event: show the notice there too */
  document.addEventListener('auxclick', function (e) {
    if (e.button !== 1) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    var url = externalUrl(a);
    if (!url) return;
    e.preventDefault();
    openDialog(a, url, true);
  });

  function init() {
    var d = document.getElementById('xl-dialog');
    if (d && d.getAttribute('data-newwin')) newWinText = d.getAttribute('data-newwin');
    scan(document);
    if ('MutationObserver' in window) {
      var queued = false;
      new MutationObserver(function () {
        if (queued) return;
        queued = true;
        (window.requestAnimationFrame || setTimeout)(function () { queued = false; scan(document); });
      }).observe(document.body, { childList: true, subtree: true });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  window.sjvnExternalLinks = { isInternalHost: isInternalHost };
})();
