/* Portal theme motion: each content block below the first screen fades and rises in once as it scrolls into view.
   Off under prefers-reduced-motion and the accessibility panel's motion switch (html[data-motion="off"]).
   If this script never runs, nothing is hidden: the hiding CSS needs html.pt-reveal-on, which only this sets. */
(function () {
  'use strict';
  if (!('IntersectionObserver' in window)) return;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var root = document.documentElement;
  if (root.getAttribute('data-motion') === 'off') return;

  function start() {
    var main = document.querySelector('main');
    if (!main || main.closest('.dms-ui')) return;   // the DMS screens keep their own single entrance
    var blocks = [];
    // the sections of the page, and the cards / rows inside them, skipping the first screen
    var sections = main.querySelectorAll(':scope > section, :scope > .section, :scope > div > section, .gp-main > section, .gp-main > h2');
    var vh = window.innerHeight || 800;
    sections.forEach(function (s) {
      if (s.getBoundingClientRect().top < vh * 0.85) return;    // already on screen: never hide it
      var items = s.querySelectorAll('.card, .grid > *, .cards > *, .cal-month, .gp-table, li.pt-card');
      if (items.length > 1 && items.length <= 24) {
        var head = s.querySelector('.section-head, h2');
        if (head) blocks.push([head, 0]);
        items.forEach(function (el, i) { blocks.push([el, Math.min(i % 4, 3) + 1]); });
      } else {
        blocks.push([s, 0]);
      }
    });
    if (!blocks.length) return;
    blocks.forEach(function (b) { b[0].setAttribute('data-pt-reveal', ''); b[0].style.setProperty('--pt-i', b[1]); });
    root.classList.add('pt-reveal-on');

    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        if (e.isIntersecting) { e.target.classList.add('is-in'); io.unobserve(e.target); }
      });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    blocks.forEach(function (b) { io.observe(b[0]); });

    // a keyboard user tabbing into a hidden block sees it at once; printing shows everything
    document.addEventListener('focusin', function (ev) {
      var t = ev.target.closest && ev.target.closest('[data-pt-reveal]:not(.is-in)');
      if (t) t.classList.add('is-in');
    });
    window.addEventListener('beforeprint', function () { blocks.forEach(function (b) { b[0].classList.add('is-in'); }); });
    // safety: never leave anything hidden (e.g. a hash jump past it)
    setTimeout(function () {
      blocks.forEach(function (b) { if (b[0].getBoundingClientRect().bottom < 0) b[0].classList.add('is-in'); });
    }, 1500);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
