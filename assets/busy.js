/* Shared Rumble loading feedback. Only enqueue on Rumble-owned screens. */
(function(){
  'use strict';
  if (window.RumbleBusy) return;
  var count = 0;
  var generation = 0;
  var timer = null;
  var navigating = false;
  var submitted = new WeakSet();

  function show(){
    if (!document.body || !count) return;
    var overlay = document.querySelector('[data-rumble-busy-overlay]');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.className = 'rumble-busy-overlay';
      overlay.setAttribute('data-rumble-busy-overlay', '');
      overlay.setAttribute('role', 'status');
      overlay.setAttribute('aria-live', 'polite');
      overlay.setAttribute('aria-label', 'Rumble is working');
      overlay.innerHTML = '<div class="rumble-busy-box"><span class="rumble-busy-spinner" aria-hidden="true"></span><strong>Working</strong></div>';
      document.body.appendChild(overlay);
    }
    document.body.classList.add('rumble-is-busy');
  }

  function set(active, immediate){
    if (active) {
      count++;
      if (immediate) {
        window.clearTimeout(timer);
        timer = null;
        show();
      } else if (!timer) {
        timer = window.setTimeout(function(){ timer = null; show(); }, 180);
      }
    } else {
      count = Math.max(0, count - 1);
      if (!count) {
        window.clearTimeout(timer);
        timer = null;
        if (document.body) document.body.classList.remove('rumble-is-busy');
      }
    }
  }

  function begin(immediate){
    var currentGeneration = generation;
    var finished = false;
    set(true, immediate);
    return function(){
      if (finished || currentGeneration !== generation) return;
      finished = true;
      set(false);
    };
  }

  function reset(){
    generation++;
    count = 0;
    navigating = false;
    submitted = new WeakSet();
    set(false);
  }

  function navigate(){
    if (navigating) return;
    navigating = true;
    set(true, true);
  }

  window.RumbleBusy = {
    set: set,
    begin: begin,
    // Buffer a clone so slow bodies remain covered, while preserving the native
    // Response (status, headers and parsing/error handling) for existing callers.
    fetch: function(){
      var finish = begin(false);
      try {
        return window.fetch.apply(window, arguments).then(function(response){
          return response.clone().arrayBuffer().then(function(){ return response; });
        }).finally(finish);
      } catch (error) {
        finish();
        return Promise.reject(error);
      }
    }
  };

  function inRumble(element){
    return element.closest('.rumble-app, .rumble-wrap, .rumble-accept, .rumble-dialog-backdrop, .eject-wrap, main.invoice, [data-rumble-busy-scope]');
  }

  function sameTab(target){ return !target || target.toLowerCase() === '_self'; }

  // Run after form handlers so rejected validation and AJAX submissions are
  // left to their own operation lifecycle. Do not disable named submitters:
  // approval decisions and other server actions depend on their values.
  window.addEventListener('submit', function(event){
    var form = event.target;
    if (event.defaultPrevented || !inRumble(form)) return;
    var button = event.submitter;
    var target = button && button.hasAttribute('formtarget') ? button.formTarget : form.target;
    if (!sameTab(target) || form.method === 'dialog') return;
    if (submitted.has(form)) { event.preventDefault(); return; }
    submitted.add(form);
    navigate();
  });

  window.addEventListener('click', function(event){
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    var link = event.target.closest('a[href]');
    if (!link || !inRumble(link) || !sameTab(link.target) || link.hasAttribute('download')) return;
    var url = new URL(link.href, window.location.href);
    if (!/^https?:$/.test(url.protocol)) return;
    if (url.hash && url.origin === window.location.origin && url.pathname === window.location.pathname && url.search === window.location.search) return;
    // Server downloads do not replace this document.
    if (/\.(pdf|csv|zip|xlsx?)(?:$)/i.test(url.pathname)) return;
    if (/pdf|download|export|print/i.test(url.searchParams.get('action') || '')) return;
    navigate();
  });

  // A canceled browser unsaved-changes prompt leaves the current document alive.
  window.addEventListener('beforeunload', function(event){
    window.setTimeout(function(){
      if (event.defaultPrevented || event.returnValue) reset();
    }, 0);
  });
  window.addEventListener('pageshow', function(event){ if (event.persisted) reset(); });
})();
