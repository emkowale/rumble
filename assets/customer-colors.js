(function(){
  'use strict';
  var active = null;
  function linkLabel(button, count){
    button.textContent = count ? 'Thread & Ink Colors · ' + count + ' saved' : 'Add Thread & Ink Colors';
  }
  function element(tag, text, className){
    var node = document.createElement(tag);
    if (text) node.textContent = text;
    if (className) node.className = className;
    return node;
  }
  function open(button){
    if (active || !window.rumbleData || !window.RumbleBusy) return;
    var form = button.closest('form');
    var customer = {order_id: button.dataset.orderId || '0'};
    ['company', 'email'].forEach(function(name){
      var field = form && form.querySelector('[name="' + name + '"]');
      customer[name] = field ? field.value.trim() : '';
    });
    var backdrop = element('div', '', 'rumble-dialog-backdrop rumble-colors-backdrop');
    backdrop.innerHTML = '<section class="rumble-dialog rumble-colors-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-colors-title" tabindex="-1">' +
      '<header><h2 id="rumble-colors-title">Thread & Ink Colors</h2></header>' +
      '<div class="rumble-colors-body"><p class="rumble-colors-owner"></p>' +
      '<p class="rumble-colors-help">Saved for this customer across jobs. These reference colors do not change existing orders.</p>' +
      '<p class="rumble-colors-status" role="status" aria-live="polite"></p>' +
      '<button type="button" data-colors-retry hidden>Try again</button>' +
      '<form class="rumble-colors-form" hidden><div data-colors-lists></div></form>' +
      '<div class="rumble-colors-discard" hidden><p>Discard unsaved color changes?</p><button type="button" data-colors-keep>Keep editing</button> <button type="button" data-colors-discard data-rumble-dialog-secondary>Discard changes</button></div></div>' +
      '<footer><button type="button" data-colors-close data-rumble-dialog-secondary>Close</button><button type="button" data-colors-save disabled>Save Colors</button></footer></section>';
    var dialog = backdrop.querySelector('[role="dialog"]');
    var editor = backdrop.querySelector('form');
    var status = backdrop.querySelector('.rumble-colors-status');
    var save = backdrop.querySelector('[data-colors-save]');
    var closeButton = backdrop.querySelector('[data-colors-close]');
    var retry = backdrop.querySelector('[data-colors-retry]');
    var discard = backdrop.querySelector('.rumble-colors-discard');
    var controller = null;
    var revision = '';
    var baseline = '';
    var saving = false;
    var ready = false;
    active = backdrop;

    function values(){
      var colors = {thread: [], ink: []};
      ['thread', 'ink'].forEach(function(type){
        editor.querySelectorAll('[data-color-type="' + type + '"] .rumble-color-row').forEach(function(row){
          var color = {};
          row.querySelectorAll('[data-color-field]').forEach(function(input){ color[input.dataset.colorField] = input.value.trim(); });
          if (Object.keys(color).some(function(key){ return color[key] !== ''; })) colors[type].push(color);
        });
      });
      return colors;
    }
    function dirty(){ return ready && JSON.stringify(values()) !== baseline; }
    function changed(){
      save.disabled = !ready || saving || !dirty();
      status.textContent = '';
      discard.hidden = true;
    }
    function message(text, error){
      status.textContent = text;
      status.classList.toggle('is-error', !!error);
    }
    function row(list, type, color){
      var entry = element('div', '', 'rumble-color-row');
      var fields = type === 'thread' ? [['name', 'Color name'], ['brand', 'Manufacturer'], ['code', 'Thread number'], ['note', 'Logo / note (optional)']] : [['name', 'Color name'], ['code', 'PMS / mixing reference'], ['note', 'Logo / note (optional)']];
      fields.forEach(function(field){
        var label = element('label', field[1]);
        var input = element('input');
        input.type = 'text';
        input.dataset.colorField = field[0];
        input.maxLength = field[0] === 'note' ? 1000 : 200;
        input.value = color[field[0]] || '';
        label.appendChild(input);
        entry.appendChild(label);
      });
      var remove = element('button', 'Remove');
      remove.type = 'button';
      remove.setAttribute('data-rumble-dialog-secondary', '');
      remove.setAttribute('aria-label', 'Remove ' + (color.name || type + ' color'));
      remove.addEventListener('click', function(){
        entry.remove();
        changed();
        list.parentElement.querySelector('[data-color-add]').focus();
      });
      entry.appendChild(remove);
      list.appendChild(entry);
      return entry;
    }
    function draw(data){
      var lists = editor.querySelector('[data-colors-lists]');
      lists.replaceChildren();
      ['thread', 'ink'].forEach(function(type){
        var section = element('section', '', 'rumble-color-section');
        section.dataset.colorType = type;
        section.appendChild(element('h3', type === 'thread' ? 'Thread Colors' : 'Ink Colors'));
        var list = element('div');
        section.appendChild(list);
        (data[type] || []).forEach(function(color){ row(list, type, color); });
        var add = element('button', type === 'thread' ? '+ Add Thread Color' : '+ Add Ink Color');
        add.type = 'button';
        add.setAttribute('data-color-add', '');
        add.setAttribute('data-rumble-dialog-secondary', '');
        add.addEventListener('click', function(){
          if (list.children.length >= 100) { message('Use up to 100 colors in each list.', true); return; }
          row(list, type, {}).querySelector('input').focus();
        });
        section.appendChild(add);
        lists.appendChild(section);
      });
      revision = data.revision;
      backdrop.querySelector('.rumble-colors-owner').textContent = data.label;
      ready = true;
      editor.hidden = false;
      baseline = JSON.stringify(values());
      linkLabel(button, data.thread.length + data.ink.length);
      changed();
    }
    async function request(operation){
      var body = new URLSearchParams(customer);
      body.set('action', 'rumble_customer_colors');
      body.set('nonce', rumbleData.nonce);
      body.set('operation', operation);
      if (operation === 'save') {
        body.set('revision', revision);
        body.set('colors', JSON.stringify(values()));
      }
      controller = new AbortController();
      var response = await window.RumbleBusy.fetch(rumbleData.ajax, {method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal});
      var json;
      try { json = await response.json(); } catch (error) { throw new Error('Unable to load or save colors. Please reload the page and try again.'); }
      if (!json || !json.success) throw new Error(json && json.data && json.data.message || 'Unable to load or save colors. Please try again.');
      return json.data;
    }
    async function load(){
      retry.hidden = true;
      message('Loading colors…');
      try {
        var data = await request('read');
        if (active !== backdrop) return;
        draw(data);
      } catch (error) {
        if (active !== backdrop || error.name === 'AbortError') return;
        message(error.message, true);
        retry.hidden = false;
      }
    }
    async function submit(event){
      if (event) event.preventDefault();
      if (saving || !ready || !dirty()) return;
      var colors = values();
      var invalid = colors.thread.concat(colors.ink).some(function(color){ return !color.name && !color.code; });
      if (invalid) { message('Enter a color name or color code for each color.', true); return; }
      saving = true;
      save.disabled = true;
      closeButton.disabled = true;
      editor.querySelectorAll('input, button').forEach(function(control){ control.disabled = true; });
      discard.hidden = true;
      try {
        var data = await request('save');
        draw(data);
        message('Colors saved for ' + data.label + '.');
      } catch (error) {
        message(error.message, true);
      } finally {
        saving = false;
        closeButton.disabled = false;
        editor.querySelectorAll('input, button').forEach(function(control){ control.disabled = false; });
        save.disabled = !dirty();
      }
    }
    function close(){
      if (saving) return;
      if (controller) controller.abort();
      backdrop.remove();
      document.removeEventListener('keydown', keydown, true);
      window.removeEventListener('beforeunload', beforeUnload);
      active = null;
      button.focus();
    }
    function beforeUnload(event){
      if (dirty()) { event.preventDefault(); event.returnValue = ''; }
    }
    function keydown(event){
      if (event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); }
      if (event.key !== 'Tab') return;
      var controls = Array.prototype.filter.call(dialog.querySelectorAll('button, input'), function(control){ return !control.disabled && control.getClientRects().length; });
      var first = controls[0], last = controls[controls.length - 1];
      if (!first) { event.preventDefault(); dialog.focus(); return; }
      if (event.shiftKey && (document.activeElement === first || !controls.includes(document.activeElement))) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && (document.activeElement === last || !controls.includes(document.activeElement))) { event.preventDefault(); first.focus(); }
    }
    closeButton.addEventListener('click', function(){
      if (!dirty()) { close(); return; }
      discard.hidden = false;
      discard.querySelector('button').focus();
    });
    backdrop.querySelector('[data-colors-keep]').addEventListener('click', function(){ discard.hidden = true; closeButton.focus(); });
    backdrop.querySelector('[data-colors-discard]').addEventListener('click', close);
    retry.addEventListener('click', load);
    save.addEventListener('click', submit);
    editor.addEventListener('submit', submit);
    editor.addEventListener('input', changed);
    document.addEventListener('keydown', keydown, true);
    window.addEventListener('beforeunload', beforeUnload);
    document.body.appendChild(backdrop);
    dialog.focus();
    load();
  }
  document.addEventListener('click', function(event){
    var button = event.target.closest('[data-rumble-customer-colors]');
    if (button) open(button);
  });
  document.addEventListener('input', function(event){
    if (!event.target.matches('[name="company"], [name="email"]')) return;
    var form = event.target.closest('form');
    var button = form && form.querySelector('[data-rumble-customer-colors]');
    if (button) button.textContent = 'Thread & Ink Colors';
  });
  document.addEventListener('rumble:customer-selected', function(event){
    var button = event.target.querySelector('[data-rumble-customer-colors]');
    if (button) linkLabel(button, Number(event.detail.color_count) || 0);
  });
})();
