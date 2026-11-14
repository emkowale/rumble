// No network, card data, or live gateway involved.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
let handler, requests = [], timers = new Map(), nextTimer = 0;
const context = {
  document: {}, Set, URLSearchParams, AbortController,
  rumblePaymentErrors: {url: '/ajax', payment_id: 1, key: 'test-key', nonce: 'test-nonce'},
  jQuery: callback => callback(() => ({on: (name, fn) => { handler = fn; }})),
  window: {
    setTimeout: fn => { timers.set(++nextTimer, fn); return nextTimer; },
    clearTimeout: id => timers.delete(id),
    RumbleBusy: {fetch: (url, options) => new Promise((resolve, reject) => {
      requests.push({url, options, resolve, reject});
      options.signal.addEventListener('abort', () => reject(new Error('aborted')));
    })}
  }
};
vm.runInNewContext(fs.readFileSync(__dirname + '/../assets/payment-errors.js', 'utf8'), context);
const flush = () => new Promise(resolve => setImmediate(resolve));
(async () => {
  handler({}, {response: {code: 'E_WC_05', text: 'DO NOT LOG gateway details'}});
  handler({}, {response: {code: 'E_WC_05'}});
  assert.equal(requests.length, 1);
  assert.equal(requests[0].options.body.get('code'), 'E_WC_05');
  assert.equal(requests[0].options.body.has('text'), false);
  handler({}, {response: {code: 'invalid'}});
  assert.equal(requests.length, 1);
  handler({}, {response: {code: 'E_WC_06'}});
  assert.equal(requests.length, 2);
  requests[0].resolve({}); await flush();
  assert.equal(timers.size, 1);
  requests[1].reject(new Error('offline')); await flush();
  assert.equal(timers.size, 0);
  handler({}, {response: {code: 'E_WC_05'}});
  for (const timer of timers.values()) timer();
  await flush();
  assert.equal(requests[2].options.signal.aborted, true);
  assert.equal(timers.size, 0);
  console.log('PASS: Browser error reporting, duplicate suppression, safe payload, overlapping requests, success, network failure, and timeout cancellation.');
})();
