/* Click and submit handling without inline handlers (the CSP blocks onclick= and onsubmit=).
   A page registers the actions it allows: portalActions.register({ name: function (el) { ... } });
   a control asks for one with data-act="name". A form with data-confirm="question" asks before it submits. */
(function () {
  'use strict';
  var fns = Object.create(null);
  window.portalActions = {
    register: function (map) { Object.keys(map).forEach(function (k) { if (typeof map[k] === 'function') fns[k] = map[k]; }); }
  };
  document.addEventListener('click', function (e) {
    var el = e.target.closest && e.target.closest('[data-act]');
    if (!el || !fns[el.getAttribute('data-act')]) return;
    e.preventDefault();
    fns[el.getAttribute('data-act')](el, e);
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f && f.hasAttribute && f.hasAttribute('data-confirm') && !window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
  }, true);
})();
