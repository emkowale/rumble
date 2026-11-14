/* Report only Authorize.Net error codes; never read card fields or gateway tokens. */
jQuery(function($){
  'use strict';
  var pending = new Set();
  $(document).on('authnetError.rumble', function(event, result){
    var code = result && result.response && result.response.code;
    if (typeof code !== 'string' || !/^E_WC_[0-9]{2}$/.test(code) || pending.has(code)) return;
    pending.add(code);
    var body = new URLSearchParams({
      action: 'rumble_payment_error', payment_id: rumblePaymentErrors.payment_id,
      key: rumblePaymentErrors.key, nonce: rumblePaymentErrors.nonce, code: code
    });
    // Failure to save diagnostics must not replace the gateway's customer error.
    var controller = new AbortController();
    var timeout = window.setTimeout(function(){ controller.abort(); }, 10000);
    window.RumbleBusy.fetch(rumblePaymentErrors.url, {method: 'POST', body: body, signal: controller.signal})
      .catch(function(){})
      .finally(function(){ window.clearTimeout(timeout); pending.delete(code); });
  });
});
