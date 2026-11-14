(function () {
  'use strict';
  var pending = false;
  function el(tag, text) { var node = document.createElement(tag); if (text !== undefined) node.textContent = text; return node; }
  async function request(operation, data) {
    var body = new URLSearchParams(Object.assign({action: 'rumble_vendor_ordering', nonce: window.rumbleData.nonce, operation: operation}, data || {}));
    var response = await window.RumbleBusy.fetch(window.rumbleData.ajax, {method: 'POST', credentials: 'same-origin', body: body});
    var result = await response.json();
    if (!result.success) throw new Error(result.data && result.data.message || 'Unable to save. Please try again.');
    return result.data;
  }
  function dialog(title) {
    var previous = document.activeElement;
    var backdrop = el('div'); backdrop.className = 'rumble-dialog-backdrop';
    var card = el('section'); card.className = 'rumble-dialog rumble-vendor-dialog'; card.setAttribute('role', 'dialog'); card.setAttribute('aria-modal', 'true'); card.setAttribute('aria-label', title); card.tabIndex = -1;
    var header = el('header'); header.append(el('h2', title));
    var content = el('div'); content.className = 'rumble-vendor-dialog-content';
    var message = el('p'); message.setAttribute('role', 'status'); message.hidden = true;
    var footer = el('footer'); var close = el('button', 'Close'); close.type = 'button'; close.setAttribute('data-rumble-dialog-secondary', '');
    function dismiss() { if (pending) return; backdrop.remove(); document.removeEventListener('keydown', keys, true); if (previous && previous.isConnected) previous.focus(); }
    function keys(event) {
      if (event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); }
      if (event.key !== 'Tab') return;
      var controls = Array.from(card.querySelectorAll('button:not(:disabled), input:not(:disabled), a[href]')).filter(function(n) { return !n.hidden; });
      if (!controls.length) { event.preventDefault(); card.focus(); return; }
      var first = controls[0], last = controls[controls.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === card)) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
    close.onclick = dismiss; footer.append(close); card.append(header, content, message, footer); backdrop.append(card); document.body.append(backdrop);
    document.addEventListener('keydown', keys, true); card.focus();
    return {content: content, footer: footer, close: close, dismiss: dismiss, message: function(text) { message.textContent = text; message.hidden = false; }};
  }
  function reload(button) {
    if (pending) return;
    pending = true; button.disabled = true;
    var finish = window.RumbleBusy.begin(true);
    try { window.location.reload(); } catch (error) { finish(); pending = false; button.disabled = false; throw error; }
  }
  async function run(button, work) {
    if (pending) return;
    pending = true; button.disabled = true;
    var finish = window.RumbleBusy.begin(true);
    try { await work(); } finally { finish(); pending = false; button.disabled = false; }
  }
  function poCopy(number) {
    var block = el('div'); block.className = 'rumble-vendor-po-copy';
    var button = el('button', 'Copy PO Number'); button.type = 'button'; button.setAttribute('data-vendor-copy-po', number);
    var status = el('span'); status.setAttribute('role', 'status'); status.setAttribute('data-vendor-copy-status', '');
    block.append(el('strong', number), button, status); return block;
  }
  document.addEventListener('click', function(event) {
    var copy = event.target.closest('[data-vendor-copy-po]');
    if (copy) {
      run(copy, async function() {
        var block = copy.closest('.rumble-vendor-po-copy'), status = block.querySelector('[data-vendor-copy-status]');
        try { await navigator.clipboard.writeText(copy.dataset.vendorCopyPo); status.textContent = 'PO number copied.'; }
        catch (error) {
          var input = block.querySelector('input');
          if (!input) { input = el('input'); input.type = 'text'; input.readOnly = true; input.value = copy.dataset.vendorCopyPo; input.setAttribute('aria-label', 'PO number to copy'); block.append(input); }
          input.focus(); input.select(); status.textContent = 'Copy the highlighted PO number.';
        }
      }); return;
    }

    var add = event.target.closest('[data-rumble-vendor-add]');
    if (add) run(add, async function() {
      var d = dialog('Add to Purchasing Cart');
      d.close.onclick = function() { reload(d.close); };
      try {
        var data = await request('preview', {order_id: add.dataset.rumbleVendorAdd});
        d.content.append(el('p', 'Enter No Purchase Needed quantities for extra stock, customer-supplied garments, shipping, or other charges. Add Quantity adjusts to the remaining amount to purchase. This saves your selections; it does not place a vendor order.'));
        var rows = [];
        (data.consolidated || []).forEach(function(group) {
          var lines = data.lines.filter(function(line) { return Object.prototype.hasOwnProperty.call(group.members, line.key); });
          var block = el('section'); block.className = 'rumble-vendor-size-group rumble-vendor-size-grid';
          var info = el('div'); info.className = 'rumble-vendor-grid-info';
          var vendorLabel = el('label', 'Vendor');
          var vendor = el('input'); vendor.type = 'text'; vendor.value = group.vendor; vendor.disabled = !lines.some(function(line) { return line.available > 0; });
          vendor.placeholder = 'Enter vendor if purchasing';
          vendor.addEventListener('input', function() { vendor.removeAttribute('aria-invalid'); });
          vendor.setAttribute('aria-label', 'Vendor for ' + group.code + ' ' + group.color + (group.youth ? ' Youth' : ''));
          vendorLabel.append(vendor); info.append(vendorLabel);
          [['Item Code', group.code], ['Description', lines[0] && lines[0].description || group.code], ['Color', group.color], ['Sizes', group.youth ? 'Youth' : 'Adult / Other']].forEach(function(pair) {
            var field = el('div'); field.append(el('span', pair[0]), el('strong', pair[1] || '—')); info.append(field);
          });
          if (Number(group.ordered_total || 0) > 0) {
            var ordered = el('p', 'Already ordered: ' + String(group.ordered_total) + ' · showing only what remains to purchase');
            ordered.className = 'rumble-vendor-ordered-note';
            info.append(ordered);
          }
          block.append(info);
          var wrap = el('div'); wrap.className = 'rumble-vendor-table-wrap';
          var table = el('table'), head = el('tr'), thead = el('thead'), tbody = el('tbody');
          head.append(el('th', 'Quantity'));
          group.sizes.forEach(function(size) { var th = el('th', size); th.scope = 'col'; head.append(th); });
          head.append(el('th', 'Total')); thead.append(head);
          var needed = el('tr'), noPurchase = el('tr'), purchase = el('tr'); purchase.className = 'rumble-vendor-purchase-row';
          [ [needed, 'Needed for Order'], [noPurchase, 'No Purchase Needed'], [purchase, 'Add Quantity'] ].forEach(function(pair) { var th = el('th', pair[1]); th.scope = 'row'; pair[0].append(th); });
          var groupRows = [], neededTotal = 0;
          group.sizes.forEach(function(size) {
            var sources = lines.filter(function(line) { return group.members[line.key] === size; });
            var available = sources.reduce(function(total, line) { return total + line.available; }, 0); neededTotal += available;
            needed.append(el('td', String(available)));
            var label = group.code + ' ' + (group.youth ? 'Youth ' : '') + size + ' ' + group.color;
            function quantityInput(prefix, value) { var input = el('input'); input.type = 'number'; input.required = true; input.min = 0; input.max = available; input.step = 1; input.value = value; input.disabled = !available; input.setAttribute('aria-label', prefix + label); return input; }
            var stock = quantityInput('No purchase needed for ', 0), qty = quantityInput('Add quantity for ', available);
            var cell = el('td'); cell.append(stock); noPurchase.append(cell); cell = el('td'); cell.append(qty); purchase.append(cell);
            var row = {lines: sources, available: available, vendor: vendor, qty: qty, stock: stock, group: group}; rows.push(row); groupRows.push(row);
          });
          var stockTotal = el('td', '0'), purchaseTotal = el('td', String(neededTotal));
          needed.append(el('td', String(neededTotal))); noPurchase.append(stockTotal); purchase.append(purchaseTotal);
          function updateTotals() {
            stockTotal.textContent = String(groupRows.reduce(function(total, row) { return total + (row.stock.checkValidity() ? Number(row.stock.value) : 0); }, 0));
            purchaseTotal.textContent = String(groupRows.reduce(function(total, row) { return total + (row.qty.checkValidity() ? Number(row.qty.value) : 0); }, 0));
          }
          groupRows.forEach(function(row) {
            row.stock.oninput = function() { if (row.stock.checkValidity()) { row.qty.value = row.available - Number(row.stock.value); row.qty.max = row.qty.value; } updateTotals(); };
            row.qty.oninput = updateTotals;
          });
          tbody.append(needed, noPurchase, purchase); table.append(thead, tbody); wrap.append(table); block.append(wrap); d.content.append(block);
        });
        var save = el('button', 'Save / Add to Cart'); save.type = 'button'; save.disabled = !data.lines.some(function(line) { return line.available > 0; }); d.footer.append(save);
        var saving = false, saved = false;
        var validation = el('div'); validation.className = 'rumble-vendor-validation'; validation.setAttribute('role', 'status'); validation.setAttribute('aria-live', 'polite');
        validation.id = 'rumble-vendor-validation'; save.setAttribute('aria-describedby', validation.id);
        d.footer.before(validation);
        function updateValidation() {
          if (saved) { validation.hidden = true; return; }
          var problems = [], selected = false, vendors = new Set();
          rows.forEach(function(row) {
            row.vendor.removeAttribute('aria-invalid'); row.qty.removeAttribute('aria-invalid'); row.stock.removeAttribute('aria-invalid');
          });
          rows.forEach(function(row) {
            var qty = Number(row.qty.value), stockQty = Number(row.stock.value);
            var label = [row.group.code, row.group.color, row.group.youth ? 'Youth' : ''].filter(Boolean).join(' · ');
            if (qty > 0 || stockQty > 0) selected = true;
            if (!row.qty.checkValidity() || !row.stock.checkValidity() || qty + stockQty > row.available) {
              var field = !row.stock.checkValidity() ? row.stock : row.qty;
              field.setAttribute('aria-invalid', 'true');
              problems.push({text: label + ': enter whole quantities from 0 to ' + row.available + ' for each size; the two quantities together cannot exceed Needed for Order.', field: field});
            }
            if (qty > 0 && !row.vendor.value.trim() && !vendors.has(row.vendor)) {
              vendors.add(row.vendor); row.vendor.setAttribute('aria-invalid', 'true');
              problems.push({text: 'Vendor missing for ' + label + '. Enter a vendor, or use No Purchase Needed for quantities you do not need to buy.', field: row.vendor});
            }
          });
          validation.replaceChildren();
          if (problems.length) {
            validation.append(el('strong', 'Fix these items before saving:'));
            var list = el('ul');
            problems.forEach(function(problem) {
              var item = el('li'), link = el('a', problem.text); link.href = '#';
              link.onclick = function(event) { event.preventDefault(); problem.field.scrollIntoView({block: 'center'}); problem.field.focus({preventScroll: true}); };
              item.append(link); list.append(item);
            }); validation.append(list);
          } else if (!selected) validation.append(el('strong', 'Enter at least one Add Quantity or No Purchase Needed quantity to save.'));
          validation.hidden = !problems.length && selected;
          save.disabled = saving || problems.length > 0 || !selected;
        }
        rows.forEach(function(row) { [row.vendor, row.qty, row.stock].forEach(function(input) { input.addEventListener('input', updateValidation); }); });
        updateValidation();
        save.onclick = function() {
          updateValidation(); if (save.disabled || pending) return;
          saving = true;
          run(save, async function() {
          try {
            var selected = [];
            rows.forEach(function(row) {
              if (!row.qty.checkValidity() || !row.stock.checkValidity() || Number(row.qty.value) + Number(row.stock.value) > row.available) throw new Error('Enter whole quantities within the available amounts.');
              var qty = Number(row.qty.value), stockQty = Number(row.stock.value); if (!qty && !stockQty) return;
              if (qty && !row.vendor.value.trim()) {
                row.vendor.setAttribute('aria-invalid', 'true');
                row.vendor.scrollIntoView({block: 'center'}); row.vendor.focus({preventScroll: true});
                throw new Error('Vendor missing for ' + [row.group.code, row.group.color, row.group.youth ? 'Youth' : ''].filter(Boolean).join(' · ') + '. Enter a vendor to purchase it, or put its quantity in No Purchase Needed if it is a charge or an item you do not need to buy.');
              }
              // Keep the original per-order requirement keys behind the combined size cell.
              row.lines.forEach(function(line) {
                var noPurchase = Math.min(stockQty, line.available); stockQty -= noPurchase;
                var purchase = Math.min(qty, line.available - noPurchase); qty -= purchase;
                if (noPurchase || purchase) selected.push({key: line.key, qty: purchase, stock_qty: noPurchase, vendor: row.vendor.value});
              });
            });
            var result = await request('add', {order_id: add.dataset.rumbleVendorAdd, lines: JSON.stringify(selected)});
            saved = true; validation.hidden = true; d.message(result.message); save.remove(); rows.forEach(function(row) { row.qty.disabled = true; row.stock.disabled = true; row.vendor.disabled = true; });
            var link = el('a', 'View Purchasing Carts'); link.href = '/rumble/purchasing/'; d.footer.append(link);
            d.close.onclick = function() { reload(d.close); };
          } catch (error) { d.message(error.message); }
        }).finally(function() { saving = false; updateValidation(); }); };
      } catch (error) { d.message(error.message); }
    });
    var button = event.target.closest('[data-vendor-action]');
    if (!button || pending) return;
    var po = button.closest('[data-vendor-po]'), op = button.dataset.vendorAction;
    if (op === 'issue') {
      var issued = false;
      run(button, async function() {
        try {
          await request('issue', {po_id: po.dataset.vendorPo});
          issued = true;
        } catch (error) { dialog('Unable to Create PO Number').message(error.message); }
      }).then(function() { if (issued) reload(button); });
      return;
    }
    var prompts = {issue: 'Create a permanent PO number for these items? This locks the cart for vendor checkout.', confirm: 'Confirm that you completed this purchase on the vendor website? This records the purchase and updates affected orders.', cancel: 'Cancel this unpurchased cart or PO? Its items will become available to add again. This does not cancel anything on a vendor website.', remove: 'Remove this item from the purchasing cart?', unlink: 'Remove this item only from its linked Rumble order? The PO and inventory record will be preserved, and that order will return to Order Goods.', receive: 'Save these cumulative received quantities? Only the newly received amounts will be recorded.'};
    var d = dialog(button.textContent); d.content.append(el('p', prompts[op])); var accept = el('button', 'Confirm'); accept.type = 'button'; d.footer.append(accept);
    accept.onclick = function() { run(accept, async function() {
      try {
        var values = {po_id: po.dataset.vendorPo};
        if (op === 'remove' || op === 'unlink') values.index = button.dataset.index;
        if (op === 'confirm') { var confirmation = po.querySelector('[data-vendor-confirmation]'); values.confirmation = confirmation ? confirmation.value : ''; }
        if (op === 'receive') { var receipts = {}; po.querySelectorAll('[data-vendor-received]').forEach(function(input) { if (!input.checkValidity()) throw new Error('Check received quantities.'); receipts[input.dataset.vendorReceived] = input.value; }); values.receipts = JSON.stringify(receipts); }
        var result = await request(op, values); d.message(result.message); if (result.po_number) d.content.append(poCopy(result.po_number)); accept.remove(); d.close.textContent = 'OK'; d.close.onclick = function() { reload(d.close); };
      } catch (error) { d.message(error.message); }
    }); };
  });
  document.addEventListener('input', function(event) {
    if (!event.target.matches('[data-vendor-search]')) return;
    var query = event.target.value.toLowerCase();
    document.querySelectorAll('[data-vendor-po]').forEach(function(po) { po.hidden = !po.textContent.toLowerCase().includes(query); });
  });
  function reveal() { if (/^#vendor-po-\d+$/.test(location.hash)) { var po = document.querySelector(location.hash); if (po) { po.open = true; po.scrollIntoView(); } } }
  window.addEventListener('hashchange', reveal); reveal();
  window.addEventListener('pageshow', function() { pending = false; });
})();
