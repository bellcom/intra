(function () {
  var header = document.querySelector('.bc-header');
  var toggle = document.querySelector('.bc-menu-toggle');
  if (!header || !toggle) {
    return;
  }
  toggle.addEventListener('click', function () {
    var open = header.classList.toggle('is-open');
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
})();
