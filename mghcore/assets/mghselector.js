(function () {
  if (window.__mghSelectorAttached) {
    return;
  }
  window.__mghSelectorAttached = true;

  document.addEventListener('change', function (ev) {
    var target = ev.target;
    if (!target || target.tagName !== 'SELECT' || target.getAttribute('data-mgh-selector') !== '1') {
      return;
    }
    var url = target.value;
    if (url) {
      window.location.href = url;
    }
  });
})();
