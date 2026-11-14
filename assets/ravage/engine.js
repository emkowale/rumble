/* Ravage placement core, adapted from Sunstreaker assets/frontend.js:
 * normalizeRect, onPointerDown/onPointerMove/endPointer (v0.1.50).
 * Keeps Sunstreaker's normalized image coordinates and 5% minimum bounds.
 * No WordPress, product, cart, order, or transport dependencies. */
(function (root) {
  'use strict';
  function clamp(n, low, high) { return Math.max(low, Math.min(high, n)); }
  function normalizeRect(rect) {
    var fallback = { x: .25, y: .25, w: .3, h: .2 }, next = {};
    ['x', 'y', 'w', 'h'].forEach(function (key) {
      var n = Number(rect && rect[key]); next[key] = Number.isFinite(n) ? n : fallback[key];
    });
    next.w = clamp(next.w, .05, 1); next.h = clamp(next.h, .05, 1);
    next.x = clamp(next.x, 0, 1 - next.w); next.y = clamp(next.y, 0, 1 - next.h);
    Object.keys(next).forEach(function (key) { next[key] = Math.round(next[key] * 1000000) / 1000000; });
    return next;
  }
  function transform(rect, mode, dx, dy) {
    var next = Object.assign({}, rect);
    if (mode === 'move') { next.x += dx; next.y += dy; }
    else { next.w = clamp(next.w + dx, .05, 1 - next.x); next.h = clamp(next.h + dy, .05, 1 - next.y); }
    return normalizeRect(next);
  }
  function create(stage, project, images, changed, selected) {
    var canvas = document.createElement('canvas'), handles = document.createElement('div'), drag = null, active = -1;
    canvas.width = project.template.width; canvas.height = project.template.height;
    canvas.setAttribute('aria-label', 'Garment mockup preview');
    stage.append(canvas, handles);
    function draw() {
      var ctx = canvas.getContext('2d');
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(images[project.template.id], 0, 0, canvas.width, canvas.height);
      project.layers.forEach(function (layer) {
        var r = normalizeRect(layer.rect), x = r.x * canvas.width, y = r.y * canvas.height, w = r.w * canvas.width, h = r.h * canvas.height;
        ctx.save();
        if (layer.type === 'logo') {
          var image = images[layer.asset.id];
          if (image) { var scale = Math.min(w / image.naturalWidth, h / image.naturalHeight); var iw = image.naturalWidth * scale, ih = image.naturalHeight * scale; ctx.drawImage(image, x + (w - iw) / 2, y + (h - ih) / 2, iw, ih); }
        } else {
          var size = h * .8, text = layer.text || '', font = layer.font || 'Arial Black';
          ctx.font = 'bold ' + size + 'px "' + font + '", sans-serif';
          var measured = ctx.measureText(text).width;
          if (measured > w * .96) size *= w * .96 / measured;
          ctx.font = 'bold ' + size + 'px "' + font + '", sans-serif';
          ctx.fillStyle = layer.color || '#ffffff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
          ctx.fillText(text, x + w / 2, y + h / 2);
        }
        ctx.restore();
      });
      Array.from(handles.children).forEach(function (el, i) {
        var r = normalizeRect(project.layers[i].rect);
        Object.assign(el.style, { left: r.x * 100 + '%', top: r.y * 100 + '%', width: r.w * 100 + '%', height: r.h * 100 + '%' });
        el.classList.toggle('is-selected', active === i);
      });
    }
    function rebuild() {
      handles.replaceChildren();
      project.layers.forEach(function (layer, i) {
        var box = document.createElement('div'), label = document.createElement('span'), handle = document.createElement('span');
        box.className = 'ravage-boundary'; box.dataset.index = i; box.tabIndex = 0; box.setAttribute('role', 'button');
        box.setAttribute('aria-label', layer.type + ' placement. Arrow keys move; Shift and arrow keys resize.');
        label.className = 'ravage-boundary-label'; label.textContent = layer.type;
        handle.className = 'ravage-boundary-handle'; handle.setAttribute('aria-hidden', 'true'); handle.textContent = '↘';
        box.append(label, handle); handles.appendChild(box);
      });
      draw();
    }
    function select(i) { active = i; draw(); selected(i); }
    function down(e) {
      var box = e.target.closest('.ravage-boundary');
      if (!box || e.button !== 0) return;
      var i = Number(box.dataset.index), bounds = stage.getBoundingClientRect();
      if (!bounds.width || !bounds.height) return;
      select(i);
      drag = { id: e.pointerId, index: i, mode: e.target.closest('.ravage-boundary-handle') ? 'resize' : 'move', x: e.clientX, y: e.clientY, width: bounds.width, height: bounds.height, origin: Object.assign({}, project.layers[i].rect), box: box };
      box.setPointerCapture(e.pointerId); e.preventDefault();
    }
    function move(e) {
      if (!drag || drag.id !== e.pointerId) return;
      project.layers[drag.index].rect = transform(drag.origin, drag.mode, (e.clientX - drag.x) / drag.width, (e.clientY - drag.y) / drag.height);
      draw(); changed(); e.preventDefault();
    }
    function end(e) {
      if (!drag || drag.id !== e.pointerId) return;
      if (e.type === 'pointercancel') { project.layers[drag.index].rect = drag.origin; draw(); }
      if (drag.box.hasPointerCapture(e.pointerId)) drag.box.releasePointerCapture(e.pointerId);
      drag = null;
    }
    function key(e) {
      var box = e.target.closest('.ravage-boundary');
      if (!box || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
      var i = Number(box.dataset.index); select(i);
      project.layers[i].rect = transform(project.layers[i].rect, e.shiftKey ? 'resize' : 'move', e.key === 'ArrowLeft' ? -.005 : e.key === 'ArrowRight' ? .005 : 0, e.key === 'ArrowUp' ? -.005 : e.key === 'ArrowDown' ? .005 : 0);
      draw(); changed(); e.preventDefault();
    }
    stage.addEventListener('pointerdown', down); stage.addEventListener('pointermove', move);
    stage.addEventListener('pointerup', end); stage.addEventListener('pointercancel', end); stage.addEventListener('keydown', key);
    rebuild();
    return { draw: draw, rebuild: rebuild, select: select, png: function () { draw(); return canvas.toDataURL('image/png'); },
      destroy: function () { stage.removeEventListener('pointerdown', down); stage.removeEventListener('pointermove', move); stage.removeEventListener('pointerup', end); stage.removeEventListener('pointercancel', end); stage.removeEventListener('keydown', key); stage.replaceChildren(); } };
  }
  root.RavageEngine = { normalizeRect: normalizeRect, transform: transform, create: create };
})(typeof window === 'undefined' ? globalThis : window);
