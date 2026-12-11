/* Sign-in page: show / hide password. The button stays hidden without JS, so the field works as a plain password box. */
(function () {
  'use strict';
  document.querySelectorAll('.auth__reveal').forEach(function (btn) {
    var input = document.getElementById(btn.getAttribute('aria-controls'));
    if (!input) return;
    var label = btn.querySelector('.sr-only');
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      var text = show ? btn.dataset.hide : btn.dataset.show;
      btn.title = text; if (label) label.textContent = text;
      input.focus({ preventScroll: true });
    });
    // never submit the password as visible text field state left on; type does not affect the posted value
    if (input.form) input.form.addEventListener('submit', function () { input.type = 'password'; });
  });
})();
