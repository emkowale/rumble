(function () {
  'use strict';
  var config = window.rumbleRavage;
  if (!config || !window.RavageEngine) return;
  function token() { var bytes = new Uint8Array(16); crypto.getRandomValues(bytes); return Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join(''); }
  function driveId(value) { var m = String(value || '').match(/(?:\/d\/|[?&]id=)([\w-]+)/); return m ? m[1] : (/^[\w-]{10,160}$/.test(value) ? value : ''); }
  function api(action, values, signal) {
    var body = new FormData(); body.append('action', 'rumble_ravage_' + action); body.append('nonce', config.nonce);
    Object.keys(values || {}).forEach(function (key) { body.append(key, values[key]); });
    return window.RumbleBusy.fetch(config.ajax, { method: 'POST', credentials: 'same-origin', body: body, signal: signal }).then(function (r) {
      return r.json().then(function (json) { if (!r.ok || !json.success) throw new Error(json.data && json.data.message || 'Ravage could not complete this request.'); return json.data; });
    });
  }
  document.addEventListener('rumble:art-dialog', function (event) {
    var art = event.detail, footer = art.backdrop.querySelector('footer');
    if (!footer) return;
    var create = document.createElement('button'); create.type = 'button'; create.textContent = 'Create Mockup'; create.dataset.ravageOpen = '1';
    footer.insertBefore(create, footer.firstChild);
    create.addEventListener('click', function () { openEditor(art, create, ''); });
    var matches = art.textarea.value.matchAll(/\/ravage-mockup-([a-f0-9]{32})\.png/g), seen = new Set(), i = 0;
    for (var match of matches) {
      if (seen.has(match[1])) continue; seen.add(match[1]); i++;
      var edit = document.createElement('button'); edit.type = 'button'; edit.textContent = 'Edit Mockup' + (i > 1 ? ' ' + i : '');
      edit.dataset.ravageToken = match[1]; footer.insertBefore(edit, create.nextSibling);
      edit.addEventListener('click', function (e) { openEditor(art, e.currentTarget, e.currentTarget.dataset.ravageToken); });
    }
  });
  function openEditor(art, trigger, savedToken) {
    var overlay = document.createElement('div'); overlay.className = 'ravage-overlay';
    overlay.innerHTML = '<section class="ravage-dialog rumble-dialog" role="dialog" aria-modal="true" aria-labelledby="ravage-title" tabindex="-1">' +
      '<h2 id="ravage-title">Create Mockup</h2>' +
      '<div class="ravage-grid"><div><div class="ravage-stage"></div><p data-ravage-template>No garment selected.</p></div><div class="ravage-controls">' +
      '<div class="ravage-browser"><strong data-folder-name>Current Folder: ~Resources</strong><div><button type="button" data-command="back">Back</button></div><label>Find<input type="search" data-filter></label><div class="ravage-file-list"></div></div>' +
      '<label class="ravage-file-button">Upload Garment<input type="file" data-template-upload accept="image/png,image/jpeg,image/webp"></label>' +
      '<div class="ravage-editor-fields" hidden>' +
      '<label class="ravage-file-button">Choose Logo<input type="file" data-upload accept="image/png,image/jpeg,image/webp"></label>' +
      '<label>Drive Logo<input data-logo-url type="text" placeholder="Paste Drive link"></label><button type="button" data-command="logo">Use Drive Logo</button>' +
      '<div class="ravage-layer-list"></div><div data-layer-fields hidden><button type="button" data-command="remove">Remove logo</button></div></div>' +
      '</div></div><p class="ravage-status" role="status" aria-live="polite"></p>' +
      '<footer><button type="button" data-command="use" disabled>Save Mockup</button><button type="button" data-command="cancel">Cancel</button></footer></section>';
    document.body.appendChild(overlay);
    var dialog = overlay.querySelector('.ravage-dialog'), stage = overlay.querySelector('.ravage-stage'), browser = overlay.querySelector('.ravage-browser'), status = overlay.querySelector('.ravage-status');
    var project = null, engine = null, images = {}, selection = -1, folders = [{ id: config.root, name: '~Resources' }], files = [], busy = false, closed = false, dirty = false, saveToken = token();
    var controller = new AbortController();
    var originalInert = art.backdrop.inert; art.backdrop.inert = true;
    function el(selector) { return overlay.querySelector(selector); }
    function message(text) { status.textContent = text || ''; }
    function changed() { dirty = true; saveToken = token(); }
    function image(asset) {
      if (images[asset.id]) return Promise.resolve();
      return new Promise(function (resolve, reject) {
        var img = new Image(), timer;
        function clean() { clearTimeout(timer); controller.signal.removeEventListener('abort', abort); }
        function abort() { clean(); img.src = ''; reject(new DOMException('Cancelled', 'AbortError')); }
        controller.signal.addEventListener('abort', abort, { once: true });
        timer = setTimeout(function () { clean(); img.src = ''; reject(new Error('The image took too long to load. Please try again.')); }, 30000);
        img.onload = function () { clean(); images[asset.id] = img; resolve(); };
        img.onerror = function () { clean(); reject(new Error('The saved garment or design image could not be loaded.')); };
        img.src = asset.url;
      });
    }
    async function run(fn) {
      if (busy || closed) return;
      busy = true; stage.inert = true; var finish = window.RumbleBusy.begin(true); message('');
      overlay.querySelectorAll('button, input, select').forEach(function (node) { node.disabled = true; });
      try { await fn(); } catch (error) { if (!closed && error.name !== 'AbortError') message(error.message || 'Could not complete the request.'); }
      finally {
        busy = false; stage.inert = false; finish();
        if (!closed) { overlay.querySelectorAll('button, input, select').forEach(function (node) { node.disabled = false; }); el('[data-command="use"]').disabled = !project; el('[data-command="back"]').disabled = folders.length < 2; }
      }
    }
    function layerFields(index) {
      selection = index;
      var layer = project && project.layers[index], fields = el('[data-layer-fields]'); fields.hidden = !layer;
      el('.ravage-layer-list').querySelectorAll('button').forEach(function (button, i) { button.setAttribute('aria-pressed', i === index ? 'true' : 'false'); });
    }
    function layers() {
      var list = el('.ravage-layer-list'); list.replaceChildren();
      project.layers.forEach(function (layer, i) { var button = document.createElement('button'); button.type = 'button'; button.textContent = (i + 1) + '. ' + layer.type; button.addEventListener('click', function () { engine.select(i); }); list.appendChild(button); });
      engine.rebuild(); layerFields(selection);
    }
    function mount() {
      if (engine) engine.destroy();
      engine = window.RavageEngine.create(stage, project, images, changed, layerFields);
      el('[data-ravage-template]').textContent = project.template.name;
      el('.ravage-editor-fields').hidden = false; browser.hidden = true; layers();
    }
    function renderFiles() {
      var list = el('.ravage-file-list'), filter = el('[data-filter]').value.toLowerCase(); list.replaceChildren();
      files.filter(function (file) { return file.mimeType === 'application/vnd.google-apps.folder' || ['image/png', 'image/jpeg', 'image/webp'].includes(file.mimeType); }).filter(function (file) { return file.name.toLowerCase().includes(filter); }).forEach(function (file) {
        var folder = file.mimeType === 'application/vnd.google-apps.folder', button = document.createElement('button');
        button.type = 'button'; button.textContent = (folder ? 'Folder: ' : '') + file.name;
        button.addEventListener('click', function () {
          run(async function () {
            if (folder) { var next = { id: file.id, name: file.name }; await browse(next, false); folders.push(next); }
            else {
              var asset = await api('asset', { id: file.id, role: 'template' }, controller.signal); await image(asset);
              project = { version: 1, template: asset, layers: project ? project.layers : [] }; changed(); mount();
            }
          });
        }); list.appendChild(button);
      });
      if (!list.children.length) list.textContent = 'No garment files found.';
    }
    async function browse(folder, refresh) {
      var result = await api('library', { folder: folder.id, refresh: refresh ? '1' : '0' }, controller.signal);
      files = result.files; el('[data-folder-name]').textContent = 'Current Folder: ' + result.name; el('[data-filter]').value = ''; browser.hidden = false; renderFiles();
    }
    function addLayer(layer) { if (project.layers.length >= 20) throw new Error('Use no more than 20 layers per mockup.'); project.layers.push(layer); selection = project.layers.length - 1; changed(); layers(); engine.select(selection); }
    function close() {
      if (closed) return; closed = true; controller.abort(); if (engine) engine.destroy(); overlay.remove(); art.backdrop.inert = originalInert; trigger.focus();
      window.removeEventListener('beforeunload', beforeUnload); window.removeEventListener('pagehide', pageHide);
    }
    function cancel() { if (busy) return; if (dirty && !window.confirm('Discard this unsaved mockup?')) return; close(); }
    function beforeUnload(e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } }
    function pageHide() { close(); }
    window.addEventListener('beforeunload', beforeUnload); window.addEventListener('pagehide', pageHide);
    overlay.addEventListener('keydown', function (e) {
      e.stopPropagation();
      if (e.key === 'Escape') e.preventDefault();
      if (e.key === 'Tab') {
        var nodes = Array.from(dialog.querySelectorAll('button, input, select, [tabindex="0"]')).filter(function (n) { return !n.disabled && n.getClientRects().length; });
        var first = nodes[0], last = nodes[nodes.length - 1];
        if (e.shiftKey && document.activeElement === first) { last.focus(); e.preventDefault(); }
        else if (!e.shiftKey && document.activeElement === last) { first.focus(); e.preventDefault(); }
      }
    });
    el('[data-filter]').addEventListener('input', renderFiles);
    el('[data-upload]').addEventListener('change', function (e) {
      var file = e.target.files[0]; if (!file || !project) return;
      if (file.size > (config.maxUploadBytes || 20 * 1024 * 1024)) { message('This image exceeds the server upload limit. Use a smaller PNG or a Drive file link.'); e.target.value = ''; return; }
      run(async function () { var asset = await api('upload', { image: file }, controller.signal); await image(asset); addLayer({ type: 'logo', asset: asset, rect: { x: .3, y: .25, w: .25, h: .25 } }); e.target.value = ''; });
    });
    el('[data-template-upload]').addEventListener('change', function (e) {
      var file = e.target.files[0]; if (!file) return;
      if (file.size > (config.maxUploadBytes || 20 * 1024 * 1024)) { message('This image exceeds the server upload limit.'); e.target.value = ''; return; }
      run(async function () { var asset = await api('upload', { image: file }, controller.signal); project = { version: 1, template: asset, layers: [] }; changed(); mount(); e.target.value = ''; });
    });
    overlay.addEventListener('click', function (event) {
      var button = event.target.closest('[data-command]'); if (!button || busy) return;
      var command = button.dataset.command;
      if (command === 'cancel') { cancel(); return; }
      if (command === 'back') { if (folders.length > 1) run(async function () { await browse(folders[folders.length - 2], false); folders.pop(); }); return; }
      if (command === 'refresh') { run(function () { return browse(folders[folders.length - 1], true); }); return; }
      if (!project) return;
      if (command === 'remove' && selection >= 0) { project.layers.splice(selection, 1); selection = -1; changed(); layers(); engine.select(-1); }
      if (command === 'logo') run(async function () {
        var id = driveId(el('[data-logo-url]').value); if (!id) throw new Error('Paste a Google Drive image file link.');
        var asset = await api('asset', { id: id, role: 'art' }, controller.signal); await image(asset); addLayer({ type: 'logo', asset: asset, rect: { x: .3, y: .25, w: .25, h: .25 } });
      });
      if (command === 'use') run(async function () {
        var png = engine.png(), json = JSON.stringify(project);
        if (config.maxPostBytes && png.length + json.length + 8192 > config.maxPostBytes) throw new Error('This proof exceeds the server save limit. Choose a smaller garment image.');
        var result = await api('save', { project: json, png: png, token: saveToken }, controller.signal);
        if (closed) return;
        var lines = art.textarea.value.split(/\r?\n/).map(function (line) { return line.trim(); }).filter(Boolean);
        if (!lines.includes(result.url)) lines.push(result.url);
        art.textarea.value = lines.join('\n'); art.textarea.dispatchEvent(new Event('input', { bubbles: true }));
        dirty = false; close();
      });
    });
    dialog.focus();
    run(async function () {
      if (savedToken) { project = await api('project', { token: savedToken }, controller.signal); await image(project.template); for (var layer of project.layers) { if (layer.asset) await image(layer.asset); } mount(); }
      else await browse(folders[0], true);
    });
  }
})();
