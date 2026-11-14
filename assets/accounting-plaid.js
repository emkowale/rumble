(function () {
  'use strict';
  var root = document.querySelector('[data-plaid]');
  if (!root || !window.RumblePlaid) return;
  var config = window.RumblePlaid, active = false, handler = null, sdk = null;
  var status = root.querySelector('[data-plaid-status]');
  function say(message, error) {
    status.textContent = message;
    status.setAttribute('role', error ? 'alert' : 'status');
  }
  function setActive(value) {
    active = value;
    root.querySelectorAll('button').forEach(function (button) {
      if (!button.hasAttribute('data-original-disabled')) button.setAttribute('data-original-disabled', button.disabled ? '1' : '0');
      button.disabled = value || button.getAttribute('data-original-disabled') === '1';
    });
  }
  async function request(operation, values) {
    var body = new URLSearchParams(values || {});
    body.set('action', 'rumble_accounting_plaid'); body.set('operation', operation); body.set('nonce', config.nonce);
    var response = await window.RumbleBusy.fetch(config.url, { method: 'POST', body: body, credentials: 'same-origin' });
    var result;
    try { result = await response.json(); } catch (e) { throw new Error('Your session may have expired. Reload Accounting and try again.'); }
    if (!response.ok || !result.success) throw new Error(result.data && result.data.message || 'Bank request failed. Please try again.');
    return result.data;
  }
  function loadSDK() {
    if (window.Plaid) return Promise.resolve();
    if (sdk) return sdk;
    sdk = new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';
      script.onload = function () { if (window.Plaid) resolve(); else { sdk = null; reject(new Error('Plaid could not start. Please try again.')); } };
      script.onerror = function () { script.remove(); sdk = null; reject(new Error('Could not load the secure bank sign-in. Check your connection and try again.')); };
      document.head.appendChild(script);
    });
    return sdk;
  }
  function cleanReturnURL() {
    if (new URL(window.location.href).searchParams.has('oauth_state_id')) window.history.replaceState({}, '', config.returnUrl + '#bank-activity');
  }
  function reloadAccounting() {
    var target = new URL(config.returnUrl + '#bank-activity', window.location.href);
    if (target.origin === window.location.origin && target.pathname === window.location.pathname && target.search === window.location.search) {
      // An anchor-only navigation does not refresh server-rendered connection controls.
      window.history.replaceState({}, '', target.href);
      window.location.reload();
    } else {
      window.location.assign(target.href);
    }
  }
  async function checkAndReload(message) {
    say(message || 'Checking bank transactions…');
    try { var result = await request('sync'); say(result.message); }
    catch (e) { say(e.message, true); }
    reloadAccounting();
  }
  async function launch(resume) {
    if (active) return;
    setActive(true); say('Opening secure bank sign-in…');
    var finish = window.RumbleBusy.begin(true);
    try {
      var results = await Promise.all([request(resume ? 'resume' : 'link'), loadSDK()]);
      var link = results[0];
      if (handler) handler.destroy();
      var options = {
        token: link.link_token,
        onLoad: function () { finish(); },
        onSuccess: async function (publicToken) {
          var finishSave = window.RumbleBusy.begin(true);
          try {
            cleanReturnURL();
            var completed = await request('complete', { public_token: publicToken || '' });
            await checkAndReload(completed.message);
          } catch (e) { say(e.message, true); }
          finally { finishSave(); finish(); setActive(false); if (handler) { handler.destroy(); handler = null; } }
        },
        onExit: function (error) {
          finish(); setActive(false); cleanReturnURL();
          say(error ? 'Chase sign-in was not completed. Check Chase access in your Plaid dashboard, then try again.' : 'Connection canceled. You can try again whenever you are ready.', !!error);
          if (handler) { handler.destroy(); handler = null; }
        }
      };
      if (resume) options.receivedRedirectUri = window.location.href;
      handler = window.Plaid.create(options); handler.open();
      say('Finish signing in and selecting accounts in the secure bank window.');
    } catch (e) { finish(); setActive(false); cleanReturnURL(); say(e.message, true); }
  }
  root.querySelectorAll('[data-plaid-op]').forEach(function (button) {
    button.addEventListener('click', async function () {
      var operation = button.getAttribute('data-plaid-op');
      if (operation === 'link') { launch(false); return; }
      if (active) return;
      setActive(true); var finish = window.RumbleBusy.begin(true);
      try {
        var result = await request(operation); say(result.message);
        reloadAccounting();
      } catch (e) { say(e.message, true); }
      finally { finish(); setActive(false); }
    });
  });
  var form = root.querySelector('[data-plaid-setup]');
  if (form) form.addEventListener('submit', async function (event) {
    event.preventDefault(); if (active) return;
    setActive(true); var finish = window.RumbleBusy.begin(true);
    try {
      var result = await request('configure', Object.fromEntries(new FormData(form))); say(result.message);
      form.querySelector('[name=secret]').value = '';
      reloadAccounting();
    } catch (e) { say(e.message, true); }
    finally { finish(); setActive(false); }
  });
  window.addEventListener('pageshow', function (event) { if (event.persisted) { setActive(false); if (handler) { handler.destroy(); handler = null; } say('Ready.'); } });
  if (new URL(window.location.href).searchParams.has('oauth_state_id')) launch(true);
})();
