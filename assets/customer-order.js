(function () {
  'use strict';
  var dialog = document.querySelector('[data-customer-lightbox]');
  if (!dialog || !dialog.showModal) return;
  var image = dialog.querySelector('[data-customer-lightbox-image]');
  var error = dialog.querySelector('[data-customer-lightbox-error]');
  var close = dialog.querySelector('[data-customer-lightbox-close]');
  var trigger = null;
  var previousOverflow = '';
  var finish = null;
  var pending = false;
  function finishLoading() { if (finish) { finish(); finish = null; } }
  function showViewer() {
    if (!pending) return;
    pending = false;
    finishLoading();
    dialog.showModal();
    close.focus();
  }
  image.addEventListener('load', showViewer);
  image.addEventListener('error', function () {
    image.hidden = true;
    error.hidden = false;
    showViewer();
  });
  document.querySelectorAll('[data-customer-mockup]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      if (dialog.open || pending) return;
      pending = true;
      trigger = link;
      previousOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      image.hidden = false;
      error.hidden = true;
      image.alt = link.querySelector('img').alt;
      if (window.RumbleBusy) finish = window.RumbleBusy.begin(true);
      image.src = link.href;
      if (image.complete && image.naturalWidth) showViewer();
    });
  });
  dialog.addEventListener('cancel', function (event) { event.preventDefault(); });
  close.addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('close', function () {
    finishLoading();
    image.removeAttribute('src');
    document.body.style.overflow = previousOverflow;
    if (trigger) trigger.focus();
  });
  window.addEventListener('pagehide', function () { pending = false; finishLoading(); });
  window.addEventListener('pageshow', function () { if (!dialog.open) document.body.style.overflow = previousOverflow; });
})();
