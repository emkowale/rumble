(function () {
  'use strict';
  // Native navigation uses RumbleBusy. Restore controls when returning via Back.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.matches('[data-rumble-shipping-form]')) return;
    var refund = event.submitter && event.submitter.matches('[data-rumble-refund]');
    if (refund && !window.confirm('Request a carrier refund for this label? The request cannot be canceled.')) {
      event.preventDefault();
      return;
    }
    if (form.dataset.shippingSubmitting === '1') {
      event.preventDefault();
      return;
    }
    form.dataset.shippingSubmitting = '1';
    // Preserve submitter semantics by disabling only after native submission begins.
    queueMicrotask(function () {
      if (event.defaultPrevented) {
        delete form.dataset.shippingSubmitting;
        return;
      }
      form.querySelectorAll('button[type="submit"]').forEach(function (button) {
        button.disabled = true;
      });
    });
  });
  window.addEventListener('pageshow', function () {
    document.querySelectorAll('[data-rumble-shipping-form]').forEach(function (form) {
      delete form.dataset.shippingSubmitting;
      form.querySelectorAll('button[type="submit"]').forEach(function (button) {
        button.disabled = false;
      });
    });
  });
})();
