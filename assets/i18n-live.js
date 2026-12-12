/* Hindi for text that scripts add to a page after it loads (the server already translated the rest).
   Watches the page and swaps whole English strings, or a known English start of a string, for Hindi from
   window.I18N_HI (assets/i18n/hi-live.js). File names, people's names and anything inside lang="en",
   [data-no-i18n], inputs, textareas, scripts and code are never touched. Loaded only on Hindi pages. */
(function () {
  'use strict';
  var D = window.I18N_HI;
  if (!D || document.documentElement.lang !== 'hi') return;
  var exact = D.exact || {}, prefix = D.prefix || [], patterns = D.patterns || [];
  var ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];
  var SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, CODE: 1, PRE: 1, KBD: 1, OPTION: 0 };

  function tr(s) {
    if (typeof s !== 'string') return s;
    var t = s.trim();
    if (!t || !/[A-Za-z]/.test(t)) return s;
    var lead = s.slice(0, s.indexOf(t)), tail = s.slice(s.indexOf(t) + t.length);
    if (Object.prototype.hasOwnProperty.call(exact, t)) return lead + exact[t] + tail;
    for (var i = 0; i < patterns.length; i++) if (patterns[i][0].test(t)) return lead + t.replace(patterns[i][0], patterns[i][1]) + tail;
    for (var j = 0; j < prefix.length; j++) if (t.indexOf(prefix[j][0]) === 0 && t.length > prefix[j][0].length) return lead + prefix[j][1] + t.slice(prefix[j][0].length) + tail;
    return s;
  }
  function skipped(el) {
    for (var n = el; n && n.nodeType === 1; n = n.parentNode) {
      if (SKIP[n.nodeName] || n.isContentEditable) return true;
      if (n.hasAttribute('data-no-i18n') || n.getAttribute('lang') === 'en') return true;
      if (n.classList && (n.classList.contains('dms-name__file') || n.classList.contains('dms-name__title') || n.classList.contains('dms-name__snip'))) return true;
    }
    return false;
  }
  function doText(node) {
    if (!node.parentNode || skipped(node.parentNode)) return;
    var v = tr(node.nodeValue);
    if (v !== node.nodeValue) node.nodeValue = v;
  }
  function doAttrs(el) {
    if (skipped(el)) return;
    for (var i = 0; i < ATTRS.length; i++) {
      var a = el.getAttribute(ATTRS[i]);
      if (a) { var v = tr(a); if (v !== a) el.setAttribute(ATTRS[i], v); }
    }
    if (el.nodeName === 'INPUT' && (el.type === 'button' || el.type === 'submit') && el.value) { var w = tr(el.value); if (w !== el.value) el.value = w; }
  }
  function walk(root) {
    if (root.nodeType === 3) { doText(root); return; }
    if (root.nodeType !== 1 || SKIP[root.nodeName]) return;
    doAttrs(root);
    var it = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
    for (var n = it.nextNode(); n; n = it.nextNode()) { if (n.nodeType === 3) doText(n); else doAttrs(n); }
  }
  // dialogs opened by scripts
  ['alert', 'confirm', 'prompt'].forEach(function (k) {
    var orig = window[k];
    if (typeof orig === 'function') window[k] = function (msg) { var a = Array.prototype.slice.call(arguments); a[0] = tr(String(msg == null ? '' : msg)); return orig.apply(window, a); };
  });
  function start() {
    walk(document.body);
    new MutationObserver(function (list) {
      list.forEach(function (m) {
        if (m.type === 'characterData') doText(m.target);
        else if (m.type === 'attributes') doAttrs(m.target);
        else m.addedNodes.forEach(walk);
      });
    }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ATTRS });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
