// Mobile checkout: the order summary sits behind the "Show order summary" button. The CSS shows the panel when it has
// the open class; this script adds and removes that class and keeps the button's label and aria-expanded in step.
(function () {
  var btn = document.querySelector('[data-sum-toggle]');
  var panel = document.getElementById('co-summary');
  if (!btn || !panel) return;
  var label = btn.querySelector('[data-sum-label]');

  btn.addEventListener('click', function () {
    var open = !panel.classList.contains('open');
    panel.classList.toggle('open', open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (label) label.textContent = open ? 'Hide order summary' : 'Show order summary';
  });
})();
