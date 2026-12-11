/* cookie-consent.js: cookie consent per DBIM v3 7.6 (Fig 40 banner, Fig 41 settings) and checklist 7.2.
   Today the portal sets only essential cookies (the PHP session cookie, and this consent cookie itself).
   Optional "functional" cookies come from embedded third-party content (the Google map on the Contact page),
   which loads only after the visitor accepts them.

   Storage: cookie sjvn_consent = {"v":1,"functional":true|false,"ts":<ms>}, Max-Age 180 days, Path=/,
   SameSite=Lax, Secure on HTTPS. No consent cookie = no choice made yet = the banner shows, functional is off.

   API: window.sjvnConsent
     .has(category)   'essential' is always true; 'functional' only after consent; anything else false
     .get()           { functional: bool, decided: bool }
     .set({functional}) save a choice (fires the 'sjvn:consent' event on document, detail = get())
     .reset()         forget the choice (the banner shows again)
     .showBanner()
   Markup hooks:
     [data-consent-banner]                     the banner (footer.php); [data-consent-accept="essential"|"all"]
     [data-consent-src][data-consent="functional"]  a placeholder that becomes an <iframe src=data-consent-src>
         once functional consent exists. Optional: data-consent-title (iframe title), data-consent-allow,
         data-consent-referrerpolicy, data-consent-allowfullscreen. The placeholder element stays (with its
         classes) and gets data-consent-loaded; its children are replaced by the iframe.
     [data-consent-grant="functional"]         a button (e.g. inside a placeholder) that grants functional consent
     form[data-consent-form]                   the Cookie Settings form: a checkbox name="functional", a submit
         button, and an optional [data-consent-status] live region for the "saved" message. */
(function () {
  'use strict';
  if (window.sjvnConsent) return;

  var NAME = 'sjvn_consent';
  var MAX_AGE = 180 * 24 * 60 * 60; /* 15552000 s */

  function read() {
    var parts = document.cookie ? document.cookie.split(';') : [];
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i].replace(/^\s+/, '');
      if (p.indexOf(NAME + '=') !== 0) continue;
      try {
        var v = JSON.parse(decodeURIComponent(p.slice(NAME.length + 1)));
        if (v && v.v === 1) return { functional: v.functional === true, decided: true };
      } catch (e) {}
    }
    return { functional: false, decided: false };
  }

  function write(functional) {
    var value = encodeURIComponent(JSON.stringify({ v: 1, functional: !!functional, ts: Date.now() }));
    var c = NAME + '=' + value + '; Max-Age=' + MAX_AGE + '; Path=/; SameSite=Lax';
    if (location.protocol === 'https:') c += '; Secure';
    document.cookie = c;
  }

  function erase() {
    document.cookie = NAME + '=; Max-Age=0; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  var state = read();

  function emit() {
    var detail = api.get();
    var ev;
    try { ev = new CustomEvent('sjvn:consent', { detail: detail }); }
    catch (e) { ev = document.createEvent('CustomEvent'); ev.initCustomEvent('sjvn:consent', false, false, detail); }
    document.dispatchEvent(ev);
  }

  var api = {
    has: function (category) {
      if (category === 'essential') return true;
      if (category === 'functional') return state.functional;
      return false;
    },
    get: function () { return { functional: state.functional, decided: state.decided }; },
    set: function (prefs) {
      write(prefs && prefs.functional);
      state = read();
      if (!state.decided) state = { functional: !!(prefs && prefs.functional), decided: true }; /* cookies blocked: keep it for this page */
      hideBanner();
      hydrate();
      syncForms();
      emit();
    },
    reset: function () { erase(); state = read(); syncForms(); showBanner(); emit(); },
    showBanner: function () { showBanner(); }
  };
  window.sjvnConsent = api;

  /* ------------------------------------------------------------ banner */
  function banner() { return document.querySelector('[data-consent-banner]'); }

  function setBannerSpace(el) {
    var h = el && !el.hidden ? Math.ceil(el.getBoundingClientRect().height) : 0;
    document.documentElement.style.setProperty('--ck-banner-h', h + 'px');
    document.documentElement.classList.toggle('has-ck-banner', h > 0);
  }

  function showBanner() {
    var el = banner();
    if (!el) return;
    el.hidden = false;
    setBannerSpace(el);
  }

  function hideBanner() {
    var el = banner();
    if (!el) return;
    var hadFocus = el.contains(document.activeElement);
    el.hidden = true;
    setBannerSpace(null);
    /* the focused button has gone: put focus on the page's main content rather than lose it */
    if (hadFocus) {
      var main = document.getElementById('main-content') || document.querySelector('main');
      if (main) {
        if (!main.hasAttribute('tabindex')) main.setAttribute('tabindex', '-1');
        try { main.focus({ preventScroll: true }); } catch (e) { main.focus(); }
      }
    }
  }

  /* ------------------------------------------------------------ placeholders -> iframes */
  function hydrate() {
    if (!state.functional) return;
    var list = document.querySelectorAll('[data-consent-src][data-consent="functional"]:not([data-consent-loaded])');
    for (var i = 0; i < list.length; i++) {
      var el = list[i];
      var src = el.getAttribute('data-consent-src');
      if (!/^https?:\/\//i.test(src || '')) continue;
      var f = document.createElement('iframe');
      f.src = src;
      f.title = el.getAttribute('data-consent-title') || el.getAttribute('aria-label') || 'Embedded content';
      f.setAttribute('loading', 'lazy');
      f.setAttribute('referrerpolicy', el.getAttribute('data-consent-referrerpolicy') || 'no-referrer-when-downgrade');
      if (el.hasAttribute('data-consent-allow')) f.setAttribute('allow', el.getAttribute('data-consent-allow'));
      if (el.hasAttribute('data-consent-allowfullscreen')) f.setAttribute('allowfullscreen', '');
      f.style.border = '0';
      var hadFocus = el.contains(document.activeElement);
      while (el.firstChild) el.removeChild(el.firstChild);
      el.appendChild(f);
      el.setAttribute('data-consent-loaded', '');
      if (hadFocus) { try { f.focus(); } catch (e) {} }
    }
  }

  /* ------------------------------------------------------------ the Cookie Settings form */
  function syncForms() {
    var forms = document.querySelectorAll('form[data-consent-form]');
    for (var i = 0; i < forms.length; i++) {
      var box = forms[i].querySelector('input[name="functional"]');
      if (box) box.checked = state.functional;
    }
  }

  function setupForms() {
    var forms = document.querySelectorAll('form[data-consent-form]');
    for (var i = 0; i < forms.length; i++) {
      (function (form) {
        form.hidden = false;
        form.addEventListener('submit', function (e) {
          e.preventDefault();
          var box = form.querySelector('input[name="functional"]');
          api.set({ functional: !!(box && box.checked) });
          var status = form.querySelector('[data-consent-status]') || document.querySelector('[data-consent-status]');
          if (status) {
            var msg = state.functional ? status.getAttribute('data-msg-all') : status.getAttribute('data-msg-essential');
            status.textContent = '';
            /* a fresh text node so a repeated save is announced again */
            setTimeout(function () { status.textContent = msg || 'Your preferences have been saved.'; }, 50);
          }
        });
      })(forms[i]);
    }
    syncForms();
    return forms.length > 0;
  }

  /* ------------------------------------------------------------ start */
  function init() {
    var hasForm = setupForms();
    var el = banner();
    if (el) {
      var btns = el.querySelectorAll('[data-consent-accept]');
      for (var i = 0; i < btns.length; i++) {
        btns[i].addEventListener('click', function () {
          api.set({ functional: this.getAttribute('data-consent-accept') === 'all' });
        });
      }
      /* no banner on the Cookie Settings page itself: the choice is being made there */
      if (!state.decided && !hasForm) showBanner();
      if ('ResizeObserver' in window) new ResizeObserver(function () { if (!el.hidden) setBannerSpace(el); }).observe(el);
    }
    document.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('[data-consent-grant]') : null;
      if (!b) return;
      e.preventDefault();
      if (b.getAttribute('data-consent-grant') === 'functional') api.set({ functional: true });
    });
    hydrate();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
