document.addEventListener('DOMContentLoaded', function () {
  // Show / hide password buttons
  document.querySelectorAll('[data-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.getAttribute('data-toggle'));
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Hide' : 'Show';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });

  // Loading state: stop double submits and show progress
  document.querySelectorAll('form[data-loading]').forEach(function (f) {
    f.addEventListener('submit', function (event) {
      if (event.defaultPrevented) return;
      var b = f.querySelector('button[type=submit]');
      if (b) { b.disabled = true; b.textContent = f.getAttribute('data-loading'); }
    });
  });
});