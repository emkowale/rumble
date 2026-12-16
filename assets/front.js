/* global rumbleData */
(function(){
  'use strict';

  function setupEmailFields(group){
    var rows = group.querySelector('[data-rumble-email-rows]');
    group.addEventListener('click', function(event){
      if (event.target.closest('[data-rumble-email-add]')) {
        var row = document.createElement('div');
        row.className = 'rumble-email-row';
        var input = document.createElement('input');
        input.type = 'email';
        input.name = 'email_extra[]';
        input.placeholder = 'name@example.com';
        input.setAttribute('data-rumble-email-input', '');
        input.setAttribute('aria-label', 'Additional email');
        input.setAttribute('aria-describedby', group.querySelector('small').id);
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'rumble-email-remove';
        remove.setAttribute('data-rumble-email-remove', '');
        remove.setAttribute('aria-label', 'Remove this email');
        remove.title = 'Remove this email';
        remove.textContent = '×';
        row.append(input, remove);
        rows.appendChild(row);
        input.focus();
        input.dispatchEvent(new Event('input', {bubbles:true}));
      } else if (event.target.closest('[data-rumble-email-remove]')) {
        var row = event.target.closest('.rumble-email-row');
        var focus = row.previousElementSibling.querySelector('input');
        row.remove();
        focus.focus();
        focus.dispatchEvent(new Event('input', {bubbles:true}));
      }
    });
  }

  function setupStageScrollbars(){
    document.querySelectorAll('.rumble-stage-scrollbar-top').forEach(function(top){
      var board = top.nextElementSibling;
      if (!board || !board.classList.contains('rumble-stage-board')) return;
      var spacer = top.firstElementChild;
      var syncing = false;
      function size(){ spacer.style.width = board.scrollWidth + 'px'; }
      function fromTop(){ if (syncing) return; syncing = true; board.scrollLeft = top.scrollLeft; syncing = false; }
      function fromBoard(){ if (syncing) return; syncing = true; top.scrollLeft = board.scrollLeft; syncing = false; }
      top.addEventListener('scroll', fromTop, {passive:true});
      board.addEventListener('scroll', fromBoard, {passive:true});
      window.addEventListener('resize', size);
      if (window.ResizeObserver) {
        var observer = new ResizeObserver(size);
        observer.observe(board);
      }
      size();
    });
  }

  // A viewport overlay keeps headers pinned even inside horizontal scrollers.
  function setupStickyItemHeaders(){
    document.querySelectorAll('.rumble-items-head, .rumble-detail-items-head, .rumble-vendor-page table thead').forEach(function(head){
      var purchasing = head.tagName === 'THEAD';
      var table = purchasing ? head.closest('table') : head.parentElement;
      var clip = table.closest('.rumble-vendor-table-wrap, .rumble-items-fieldset') || table;
      var overlay = document.createElement('div');
      overlay.className = 'rumble-items-pinned';
      overlay.setAttribute('aria-hidden', 'true');
      overlay.hidden = true;
      var copy = head.cloneNode(true);
      var purchasingTable;
      if (purchasing) {
        overlay.classList.add('rumble-vendor-page');
        purchasingTable = document.createElement('table');
        purchasingTable.appendChild(copy);
        overlay.appendChild(purchasingTable);
      } else {
        overlay.appendChild(copy);
      }
      var mobileTitle = document.createElement('div');
      mobileTitle.className = 'rumble-items-pinned-title';
      mobileTitle.textContent = 'Items';
      overlay.appendChild(mobileTitle);
      document.body.appendChild(overlay);
      var pending = false;
      function update(){
        pending = false;
        var rect = table.getBoundingClientRect();
        var bounds = clip.getBoundingClientRect();
        var mobile = getComputedStyle(head).display === 'none';
        var appbar = document.querySelector('.rumble-appbar');
        var top = appbar && getComputedStyle(appbar).position === 'sticky'
          ? Math.max(0, appbar.getBoundingClientRect().bottom) : 0;
        var height = mobile ? 42 : head.getBoundingClientRect().height;
        var start = mobile ? rect.top : head.getBoundingClientRect().top;
        overlay.hidden = !height || start >= top || rect.bottom <= top || !table.getClientRects().length
          || (purchasing && (!table.closest('details').open || table.closest('details').hidden));
        if (overlay.hidden) return;
        var left = Math.max(0, bounds.left);
        overlay.style.left = left + 'px';
        overlay.style.width = Math.max(0, Math.min(window.innerWidth, bounds.right) - left) + 'px';
        overlay.style.top = Math.min(top, rect.bottom - height) + 'px';
        overlay.style.height = height + 'px';
        copy.style.display = mobile ? 'none' : (purchasing ? 'table-header-group' : 'grid');
        mobileTitle.style.display = mobile ? 'flex' : 'none';
        var positioned = purchasing ? purchasingTable : copy;
        positioned.style.width = rect.width + 'px';
        positioned.style.transform = 'translateX(' + (rect.left - left) + 'px)';
        if (purchasing) {
          head.querySelectorAll('th').forEach(function(cell, index){
            copy.querySelectorAll('th')[index].style.width = cell.getBoundingClientRect().width + 'px';
          });
        }
      }
      function schedule(){
        if (!pending) { pending = true; window.requestAnimationFrame(update); }
      }
      window.addEventListener('scroll', schedule, {passive:true});
      clip.addEventListener('scroll', schedule, {passive:true});
      window.addEventListener('resize', schedule);
      window.addEventListener('pageshow', schedule);
      if (purchasing) table.closest('details').addEventListener('toggle', schedule);
      if (window.ResizeObserver) {
        var observer = new ResizeObserver(schedule);
        observer.observe(table);
        var appbar = document.querySelector('.rumble-appbar');
        if (appbar) observer.observe(appbar);
      }
      update();
    });
  }

  document.addEventListener('click', function(event){
    var button = event.target.closest('[data-rumble-remove-order]');
    if (!button || button.disabled) return;
    var form = button.closest('form');
    if (form && form.dataset.rumbleSaving === '1') return;
    var operation = button.dataset.rumbleRemoveOrder;
    button.disabled = true;
    showRumbleConfirm(operation === 'delete'
      ? 'Move this Draft to Trash? It will be removed from the active queue and can be restored later. Unsaved edits will be discarded.'
      : 'Cancel this Quote? The order will be kept as Cancelled and removed from the active queue. Unsaved edits will be discarded.',
      operation === 'delete' ? 'Delete Draft' : 'Cancel Quote',
      operation === 'delete' ? 'Delete' : 'Cancel Quote', 'Keep Order').then(function(answer){
      if (answer !== 'yes') return;
      if (form) form.dataset.rumbleSaving = '1';
      var body = new URLSearchParams({action:'rumble_remove_order', nonce:rumbleData.nonce,
        order_id:button.dataset.rumbleOrderId, operation:operation});
      return window.RumbleBusy.fetch(rumbleData.ajax, {method:'POST', credentials:'same-origin', body:body})
        .then(function(response){ return response.json().then(function(json){
          if (!response.ok || !json.success) throw new Error((json.data || {}).message || 'Unable to update order.');
          window.location.href = json.data.redirect;
        }); });
    }).catch(function(error){ showRumbleDialog(error.message || 'Unable to update order.', 'Order Update Failed'); })
      .finally(function(){ button.disabled = false; if (form) form.dataset.rumbleSaving = '0'; });
  });

  function setRumbleBusy(active){ window.RumbleBusy.set(active); }
  function setRumbleBusyNow(){ window.RumbleBusy.set(true, true); }

  function closeOfficeMenu(restoreFocus){
    var office = document.querySelector('[data-rumble-office]');
    if (!office || !office.open) return;
    office.open = false;
    if (restoreFocus) office.querySelector('summary').focus();
  }
  document.addEventListener('click', function(event){
    if (!event.target.closest('[data-rumble-office]')) closeOfficeMenu(false);
  });
  document.addEventListener('keydown', function(event){
    if (event.key === 'Escape') closeOfficeMenu(true);
  });
  document.addEventListener('focusin', function(event){
    if (!event.target.closest('[data-rumble-office]')) closeOfficeMenu(false);
  });
  window.addEventListener('pageshow', function(){ closeOfficeMenu(false); });

  function digitsOnly(value){
    return String(value || '').replace(/\D/g, '');
  }

  function decimalOnly(value, allowNegative){
    var raw = String(value || '');
    var sign = allowNegative && /^\s*\$?\s*-/.test(raw) ? '-' : '';
    var cleaned = raw.replace(/[^0-9.]/g, '');
    var firstDot = cleaned.indexOf('.');
    if (firstDot === -1) return sign + cleaned;
    return sign + cleaned.slice(0, firstDot + 1) + cleaned.slice(firstDot + 1).replace(/\./g, '');
  }

  function moneyFromInput(value){
    var cleaned = decimalOnly(value, true);
    var amount = parseFloat(cleaned);
    return Number.isFinite(amount) ? amount : 0;
  }

  function formatUsd(amount){
    return amount ? '$' + amount.toFixed(2) : '';
  }

  function showRumbleDialog(message, title, details){
    var existing = document.querySelector('.rumble-dialog-backdrop');
    if (existing) existing.remove();
    var detailHtml = '';
    if (Array.isArray(details) && details.length) {
      detailHtml = '<ul>' + details.map(function(item){ return '<li>' + escapeHtml(item) + '</li>'; }).join('') + '</ul>';
    }

    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop';
    backdrop.innerHTML =
      '<section class="rumble-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-dialog-title" tabindex="-1">' +
        '<header><h2 id="rumble-dialog-title">' + escapeHtml(title || 'Rumble') + '</h2></header>' +
        '<p>' + escapeHtml(message || '') + '</p>' +
        detailHtml +
        '<footer><button type="button" data-rumble-dialog-close>OK</button></footer>' +
      '</section>';

    function close(){
      backdrop.remove();
      document.removeEventListener('keydown', onKeydown);
    }

    function onKeydown(event){
      if (event.key === 'Escape') event.preventDefault();
    }

    backdrop.addEventListener('click', function(event){
      if (event.target.closest('[data-rumble-dialog-close]')) close();
    });
    document.addEventListener('keydown', onKeydown);
    document.body.appendChild(backdrop);
    var dialog = backdrop.querySelector('.rumble-dialog');
    var button = backdrop.querySelector('[data-rumble-dialog-close]');
    if (dialog) dialog.focus();
    if (button) window.setTimeout(function(){ button.focus(); }, 0);
  }

  function showRumbleConfirm(message, title, yesLabel, noLabel){
    return new Promise(function(resolve){
      var existing = document.querySelector('.rumble-dialog-backdrop');
      if (existing) existing.remove();

      var backdrop = document.createElement('div');
      backdrop.className = 'rumble-dialog-backdrop';
      backdrop.innerHTML =
        '<section class="rumble-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-confirm-title" tabindex="-1">' +
          '<header><h2 id="rumble-confirm-title">' + escapeHtml(title || 'Unsaved Changes') + '</h2></header>' +
          '<p>' + escapeHtml(message || '') + '</p>' +
          '<footer>' +
            '<button type="button" data-rumble-confirm-secondary data-rumble-confirm-no>' + escapeHtml(noLabel || 'No') + '</button>' +
            '<button type="button" data-rumble-confirm-yes>' + escapeHtml(yesLabel || 'Yes') + '</button>' +
          '</footer>' +
        '</section>';

      function close(value){
        backdrop.remove();
        document.removeEventListener('keydown', onKeydown);
        resolve(value);
      }

      function onKeydown(event){
        if (event.key === 'Escape') event.preventDefault();
      }

      backdrop.addEventListener('click', function(event){
        if (event.target.closest('[data-rumble-confirm-yes]')) close('yes');
        else if (event.target.closest('[data-rumble-confirm-no]')) close('no');
      });
      document.addEventListener('keydown', onKeydown);
      document.body.appendChild(backdrop);
      var yes = backdrop.querySelector('[data-rumble-confirm-yes]');
      var dialog = backdrop.querySelector('.rumble-dialog');
      if (dialog) dialog.focus();
      if (yes) window.setTimeout(function(){ yes.focus(); }, 0);
    });
  }

  function setupCustomerTextButtons(){
    document.querySelectorAll('[data-rumble-customer-text]').forEach(function(button){
      button.addEventListener('click', function(){
        if (document.querySelector('.rumble-dialog-backdrop')) return;
        var number = button.getAttribute('data-rumble-customer-text');
        if (!/^\+?[0-9]+$/.test(number)) return;
        var storeAddress = window.rumbleData && Array.isArray(rumbleData.storeAddress) ? rumbleData.storeAddress : [];
        var message = [
          'Your order is ready for pickup at The Bear Traxs!',
          '',
        ].concat(storeAddress).concat([
          'Monday-Friday, 9am-5pm',
          '',
          'Need a later pickup? Reply here and we can arrange a time.',
          '',
          'Thank you for choosing us! We look forward to seeing you. 🙂'
        ]).join('\n');
        var backdrop = document.createElement('div');
        backdrop.className = 'rumble-dialog-backdrop';
        backdrop.innerHTML = '<section class="rumble-dialog rumble-text-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-text-title" aria-describedby="rumble-text-message" tabindex="-1">' +
          '<header><h2 id="rumble-text-title">Text Customer</h2></header>' +
          '<p id="rumble-text-message" class="rumble-text-message">' + escapeHtml(message) + '</p>' +
          '<footer><button type="button" data-rumble-dialog-secondary>Cancel</button>' +
          '<a data-rumble-text-other>Other</a><a data-rumble-text-pickup>Pickup Message</a></footer></section>';
        var other = backdrop.querySelector('[data-rumble-text-other]');
        var pickup = backdrop.querySelector('[data-rumble-text-pickup]');
        var ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        other.href = 'sms:' + number;
        pickup.href = 'sms:' + number + (ios ? '&' : '?') + 'body=' + encodeURIComponent(message);
        function close(){
          backdrop.remove();
          document.removeEventListener('keydown', onKeydown);
          button.focus();
        }
        function onKeydown(event){
          if (event.key === 'Escape') event.preventDefault();
          if (event.key === 'Tab') {
            var first = backdrop.querySelector('button');
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); pickup.focus(); }
            else if (!event.shiftKey && document.activeElement === pickup) { event.preventDefault(); first.focus(); }
          }
        }
        backdrop.addEventListener('click', function(event){
          if (event.target.closest('button')) close();
          // Let the phone handle the SMS link before restoring focus.
          else if (event.target.closest('a')) window.setTimeout(close, 0);
        });
        document.body.appendChild(backdrop);
        document.addEventListener('keydown', onKeydown);
        backdrop.querySelector('button').focus();
      });
    });
  }

  function taxRate(){
    var rate = window.rumbleData ? parseFloat(rumbleData.taxRate) : 0;
    return Number.isFinite(rate) ? rate : 0;
  }

  function formatPhone(input){
    var d = digitsOnly(input.value).slice(0, 10);
    if (d.length > 6) input.value = d.slice(0, 3) + '-' + d.slice(3, 6) + '-' + d.slice(6);
    else if (d.length > 3) input.value = d.slice(0, 3) + '-' + d.slice(3);
    else input.value = d;
  }

  function resizeDescription(textarea){
    textarea.style.height = '42px';
    textarea.style.height = Math.max(42, textarea.scrollHeight) + 'px';
  }

  function updateLineTotal(row){
    if (row.classList.contains('is-separator')) return;
    var sizeInputs = row.querySelectorAll('[data-rumble-size-qty]');
    var qty = 0;
    sizeInputs.forEach(function(input){
      qty += parseInt(digitsOnly(input.value), 10) || 0;
    });

    var qtyInput = row.querySelector('[data-rumble-qty]');
    if (qtyInput) qtyInput.value = qty || '';

    var priceInput = row.querySelector('[data-rumble-price]');
    var totalInput = row.querySelector('[data-rumble-total]');
    if (!totalInput) return;

    var price = moneyFromInput(priceInput ? priceInput.value : '');
    var billableQty = qty || (price !== 0 ? 1 : 0);
    var subtotal = billableQty * price;
    var taxable = !!row.querySelector('[data-rumble-sales-tax]:checked');
    totalInput.value = formatUsd(subtotal + (taxable ? subtotal * taxRate() : 0));
    updateOrderTotals(row.closest('form'));
  }

  function itemRows(form){
    return Array.prototype.slice.call(form.querySelectorAll('.rumble-items-row:not(.rumble-items-head):not(.rumble-row-placeholder)'));
  }

  function rowHasData(row){
    if (row.classList.contains('is-separator')) return true;
    return Array.prototype.some.call(row.querySelectorAll('input, select, textarea'), function(field){
      if (field.matches('[data-rumble-art-links]')) return parseArtLinks(field.value).length > 0;
      if (field.type === 'hidden' || field.matches('[data-rumble-qty], [data-rumble-total]')) return false;
      if (field.type === 'checkbox') return field.checked;
      return String(field.value || '').trim() !== '';
    });
  }

  function renumberItemRows(form){
    itemRows(form).forEach(function(row, index){
      var rowNumber = index + 1;
      row.querySelectorAll('[name]').forEach(function(field){
        field.name = field.name.replace(/^items\[\d+\]/, 'items[' + rowNumber + ']');
      });
      row.querySelectorAll('[data-rumble-drag-row]').forEach(function(handle){
        handle.setAttribute('aria-label', 'Move line item ' + rowNumber);
        handle.setAttribute('title', 'Move line item');
        var text = handle.querySelector('.screen-reader-text');
        if (text) text.textContent = 'Move line item ' + rowNumber;
      });
      row.querySelectorAll('[aria-label]').forEach(function(field){
        field.setAttribute('aria-label', field.getAttribute('aria-label').replace(/\s+\d+$/, ' ' + rowNumber));
      });
    });
  }

  function syncDecorMethods(menu){
    if (!menu) return;
    var selected = Array.prototype.map.call(menu.querySelectorAll('[data-rumble-decor-option]:checked'), function(input){ return input.value; });
    menu.querySelector('[data-rumble-decor-value]').value = selected.join(', ');
    menu.querySelector('summary').textContent = selected.join(', ') || 'None selected';
  }

  function resetItemRow(row){
    row.classList.remove('is-separator');
    row.querySelectorAll('[disabled]').forEach(function(field){ field.disabled = false; });
    var description = row.querySelector('[data-rumble-description]');
    if (description) description.placeholder = 'Description';
    row.querySelectorAll('input, select, textarea').forEach(function(field){
      if (field.type === 'checkbox') field.checked = false;
      else field.value = '';
    });
    row.querySelectorAll('[data-rumble-decor]').forEach(function(menu){ menu.open = false; syncDecorMethods(menu); });
    updateLineTotal(row);
    updateArtButton(row);
    row.querySelectorAll('[data-rumble-description]').forEach(resizeDescription);
  }

  function setSeparatorRow(row){
    row.classList.add('is-separator');
    row.querySelectorAll('input, select, textarea').forEach(function(field){
      if (field.matches('[data-rumble-description]')) { field.placeholder = 'Section description…'; return; }
      if (field.matches('[data-rumble-row-type]')) { field.value = 'separator'; return; }
      if (field.type === 'checkbox') field.checked = false;
      else field.value = field.matches('[data-rumble-art-links]') ? '[]' : '';
      field.disabled = true;
    });
    row.querySelectorAll('[data-rumble-description]').forEach(resizeDescription);
    updateOrderTotals(row.closest('form'));
  }

  function cloneItemRow(row){
    var clone = row.cloneNode(true);
    resetItemRow(clone);
    return clone;
  }

  function duplicateItemRow(row, sizeChoice){
    var clone = row.cloneNode(true);
    var sourceFields = row.querySelectorAll('input, select, textarea');
    var cloneFields = clone.querySelectorAll('input, select, textarea');

    sourceFields.forEach(function(field, index){
      var cloneField = cloneFields[index];
      if (!cloneField) return;
      if (field.type === 'checkbox' || field.type === 'radio') cloneField.checked = field.checked;
      else cloneField.value = field.value;
    });

    if (sizeChoice) {
      clone.querySelectorAll('[data-rumble-size-qty]').forEach(function(input){
        input.value = /\[other\]$/.test(input.name) ? String(sizeChoice.qty) : '';
      });
      var description = clone.querySelector('[data-rumble-description]');
      if (description) description.value = description.value.trimEnd() + ' - ' + sizeChoice.size;
      var price = clone.querySelector('[data-rumble-price]');
      if (price && sizeChoice.size !== 'Other') {
        price.value = formatUsd(moneyFromInput(price.value) + sizeChoice.markup);
      }
    }

    // Duplicate controls belong to this row; insert immediately after that
    // row so the new item never gets appended or placed after a later line.
    row.insertAdjacentElement('afterend', clone);
    clone.querySelectorAll('[data-rumble-description]').forEach(resizeDescription);
    clone.querySelectorAll('[data-rumble-vendor]').forEach(collapseVendorSelect);
    updateArtButton(clone);
    updateLineTotal(clone);
    renumberItemRows(row.closest('form'));
    syncDynamicItemRows(row.closest('form'));
    var firstEditable = clone.querySelector('select, input:not([type="hidden"]):not([readonly]), textarea, button');
    if (firstEditable) firstEditable.focus();
  }

  function openDuplicateDialog(row){
    if (document.querySelector('.rumble-dialog-backdrop')) return;
    var previousFocus = document.activeElement;
    var markups = window.rumbleData && rumbleData.largeSizeMarkups || {};
    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop';
    backdrop.innerHTML =
      '<section class="rumble-dialog rumble-duplicate-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-duplicate-title" tabindex="-1">' +
        '<header><h2 id="rumble-duplicate-title">Duplicate Line Item</h2></header>' +
        '<form data-rumble-duplicate-form>' +
          '<div class="rumble-duplicate-fields">' +
            '<label>Size<select name="size"><option>2XL</option><option>3XL</option><option>4XL</option><option>5XL</option><option>Other</option></select></label>' +
            '<label>Quantity<input name="quantity" type="number" min="1" step="1" required inputmode="numeric"></label>' +
          '</div>' +
          '<p data-rumble-duplicate-price aria-live="polite"></p>' +
          '<footer>' +
            '<button type="button" data-rumble-dialog-secondary data-rumble-duplicate-cancel>Cancel</button>' +
            '<button type="button" data-rumble-dialog-secondary data-rumble-normal-duplicate>Normal Duplicate</button>' +
            '<button type="submit">Duplicate Size</button>' +
          '</footer>' +
        '</form>' +
      '</section>';
    var form = backdrop.querySelector('form');
    var size = form.elements.size;
    var quantity = form.elements.quantity;
    var submit = form.querySelector('[type="submit"]');
    var closed = false;

    function refreshPrice(){
      var markup = Number(markups[size.value]);
      var sourcePrice = row.querySelector('[data-rumble-price]');
      var price = moneyFromInput(sourcePrice ? sourcePrice.value : '');
      var hasMarkup = Number.isFinite(markup);
      // Extended-size metadata is optional. A missing Bumblebee markup must not
      // block duplication: keep the source row's editable price and let staff
      // adjust it on the new line.
      submit.disabled = false;
      form.querySelector('[data-rumble-duplicate-price]').textContent = size.value === 'Other'
        ? 'Other keeps the original price. You can edit it on the new line.'
        : hasMarkup
          ? 'Price each: $' + (price + markup).toFixed(2)
          : 'Bumblebee has no price for this size. The new line will keep the current price ($' + price.toFixed(2) + '); edit it if needed.';
    }
    function close(){
      if (closed) return;
      closed = true;
      backdrop.remove();
      document.removeEventListener('keydown', onKeydown);
      if (previousFocus && previousFocus.isConnected) previousFocus.focus();
    }
    function onKeydown(event){
      if (event.key === 'Escape') {
        event.preventDefault();
      } else if (event.key === 'Tab') {
        var fields = Array.prototype.slice.call(backdrop.querySelectorAll('select, input, button:not(:disabled)'));
        var first = fields[0];
        var last = fields[fields.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault(); last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault(); first.focus();
        }
      }
    }
    size.addEventListener('change', refreshPrice);
    quantity.addEventListener('input', function(){ quantity.setCustomValidity(''); });
    form.addEventListener('submit', function(event){
      event.preventDefault();
      if (closed || submit.disabled) return;
      var qty = Number(quantity.value);
      quantity.setCustomValidity(Number.isSafeInteger(qty) && qty > 0 ? '' : 'Enter a whole quantity of at least 1.');
      if (!form.reportValidity()) return;
      var choice = { size: size.value, qty: qty, markup: Number.isFinite(Number(markups[size.value])) ? Number(markups[size.value]) : 0 };
      close();
      duplicateItemRow(row, choice);
    });
    backdrop.addEventListener('click', function(event){
      if (closed) return;
      if (event.target.closest('[data-rumble-duplicate-cancel]')) close();
      else if (event.target.closest('[data-rumble-normal-duplicate]')) {
        close();
        duplicateItemRow(row);
      }
    });
    document.addEventListener('keydown', onKeydown);
    document.body.appendChild(backdrop);
    refreshPrice();
    size.focus();
  }

  function setupItemRowDragging(form){
    var table = form.querySelector('.rumble-items-table');
    if (!table || table.dataset.rumbleDraggingReady === '1') return;
    table.dataset.rumbleDraggingReady = '1';

    var drag = null;
    var pendingDrag = null;

    function dragExcludedTarget(target){
      return !!target.closest('[data-rumble-art-button], [data-rumble-delete-row], [data-rumble-duplicate-row], [data-rumble-add-separator], [data-rumble-decor], input[type="checkbox"], a');
    }

    function rowFromPoint(clientY){
      var rows = itemRows(form).filter(function(row){
        return !drag || row !== drag.row;
      });
      var closest = null;
      var closestOffset = 0;
      var closestDistance = Infinity;

      rows.forEach(function(row){
        var rect = row.getBoundingClientRect();
        var center = rect.top + (rect.height / 2);
        var distance = Math.abs(clientY - center);
        if (distance < closestDistance) {
          closest = row;
          closestOffset = clientY > center ? 1 : 0;
          closestDistance = distance;
        }
      });

      return closest ? {row: closest, after: closestOffset === 1} : null;
    }

    function startDrag(event, pending){
      var row = pending.row;
      var rect = row.getBoundingClientRect();
      var placeholder = document.createElement('div');
      placeholder.className = 'rumble-items-row rumble-row-placeholder';
      placeholder.style.height = rect.height + 'px';
      placeholder.setAttribute('aria-hidden', 'true');
      row.parentElement.insertBefore(placeholder, row.nextSibling);

      drag = {
        row: row,
        placeholder: placeholder,
        captureTarget: pending.captureTarget,
        pointerId: event.pointerId,
        startY: pending.startY,
        offsetY: event.clientY - rect.top,
        width: rect.width,
        left: rect.left
      };

      row.classList.add('is-row-dragging');
      row.style.position = 'fixed';
      row.style.zIndex = '10001';
      row.style.left = rect.left + 'px';
      row.style.top = rect.top + 'px';
      row.style.width = rect.width + 'px';
      row.style.transform = 'scale(1.01)';
      row.style.transformOrigin = 'center center';
      row.style.pointerEvents = 'none';
      table.classList.add('is-reordering');

      if (pending.captureTarget && pending.captureTarget.setPointerCapture) {
        pending.captureTarget.setPointerCapture(event.pointerId);
      }
    }

    function finishDrag(){
      pendingDrag = null;
      if (!drag) return;
      var row = drag.row;
      var placeholder = drag.placeholder;
      row.classList.remove('is-row-dragging');
      row.style.position = '';
      row.style.zIndex = '';
      row.style.left = '';
      row.style.top = '';
      row.style.width = '';
      row.style.transform = '';
      row.style.transformOrigin = '';
      row.style.pointerEvents = '';
      if (placeholder && placeholder.parentElement) {
        placeholder.parentElement.insertBefore(row, placeholder);
        placeholder.remove();
      }
      table.classList.remove('is-reordering');
      if (drag.captureTarget && drag.captureTarget.releasePointerCapture) {
        try {
          drag.captureTarget.releasePointerCapture(drag.pointerId);
        } catch (error) {}
      }
      drag = null;
      renumberItemRows(form);
      syncDynamicItemRows(form);
      updateOrderTotals(form);
    }

    table.addEventListener('pointerdown', function(event){
      var handle = event.target.closest('[data-rumble-drag-row]');
      if (!handle) return;

      var row = handle.closest('.rumble-items-row');
      if (!row || row.classList.contains('rumble-items-head')) return;
      if (!table.contains(row) || dragExcludedTarget(event.target)) return;

      pendingDrag = {
        row: row,
        captureTarget: handle,
        pointerId: event.pointerId,
        startX: event.clientX,
        startY: event.clientY
      };
      event.preventDefault();
      startDrag(event, pendingDrag);
    });

    table.addEventListener('pointermove', function(event){
      if (pendingDrag && !drag && event.pointerId === pendingDrag.pointerId) {
        var dx = Math.abs(event.clientX - pendingDrag.startX);
        var dy = Math.abs(event.clientY - pendingDrag.startY);
        if (dx < 6 && dy < 6) return;
        event.preventDefault();
        startDrag(event, pendingDrag);
      }

      if (!drag || event.pointerId !== drag.pointerId) return;
      event.preventDefault();
      drag.row.style.top = (event.clientY - drag.offsetY) + 'px';

      var target = rowFromPoint(event.clientY);
      if (!target || !target.row || target.row === drag.row) return;
      if (target.after) {
        target.row.parentElement.insertBefore(drag.placeholder, target.row.nextSibling);
      } else {
        target.row.parentElement.insertBefore(drag.placeholder, target.row);
      }
    });

    table.addEventListener('pointerup', function(event){
      if (pendingDrag && !drag && event.pointerId === pendingDrag.pointerId) {
        pendingDrag = null;
        return;
      }
      if (!drag || event.pointerId !== drag.pointerId) return;
      finishDrag();
    });

    table.addEventListener('pointercancel', function(event){
      if (pendingDrag && !drag && event.pointerId === pendingDrag.pointerId) {
        pendingDrag = null;
        return;
      }
      if (!drag || event.pointerId !== drag.pointerId) return;
      finishDrag();
    });
  }

  function deleteItemRow(row){
    var form = row.closest('form');
    var rows = form ? itemRows(form) : [];

    if (rows.length <= 1) {
      resetItemRow(row);
    } else {
      row.remove();
    }

    if (form) {
      syncDynamicItemRows(form);
      updateOrderTotals(form);
    }
  }

  function parseArtLinks(value){
    if (!value) return [];
    try {
      var parsed = JSON.parse(value);
      if (Array.isArray(parsed)) return parsed.filter(function(item){
        return item && String(item.url || item).trim() !== '';
      }).map(function(item){
        return typeof item === 'string' ? {url: item} : item;
      });
    } catch (error) {
      return String(value).split(/[\r\n,]+/).map(function(url){
        return {url: url.trim()};
      }).filter(function(item){
        return item.url !== '';
      });
    }
    return [];
  }

  function driveIdFromUrl(url){
    var text = String(url || '');
    try {
      var host = new URL(text, window.location.href).hostname.toLowerCase();
      if (!/(^|\.)google\.com$|(^|\.)drive\.google\.com$/.test(host)) return '';
    } catch (error) {
      return '';
    }
    var match = text.match(/\/folders\/([a-zA-Z0-9_-]+)/) || text.match(/\/file\/d\/([a-zA-Z0-9_-]+)/) || text.match(/[?&]id=([a-zA-Z0-9_-]+)/);
    return match ? match[1] : '';
  }

  function directImageUrl(url){
    var text = String(url || '').trim();
    if (!/^https?:\/\//i.test(text)) return '';
    try {
      var parsed = new URL(text, window.location.href);
      return /\.(png|jpe?g|gif|webp|svg)$/i.test(parsed.pathname) ? text : '';
    } catch (error) {
      return '';
    }
  }

  function firstArtPreviewUrl(text){
    var link = normalizeArtLinks(text)[0];
    if (!link || !link.url) return '';
    try {
      var parsed = new URL(link.url, window.location.href);
      if (!/^https?:$/i.test(parsed.protocol)) return '';
      return parsed.href;
    } catch (error) {
      return '';
    }
  }

  function artPreviewEmbedUrl(url){
    var text = String(url || '').trim();
    var driveId = driveIdFromUrl(text);
    if (!driveId) return text;
    return text.indexOf('/folders/') !== -1
      ? 'https://drive.google.com/embeddedfolderview?id=' + encodeURIComponent(driveId) + '#grid'
      : 'https://drive.google.com/file/d/' + encodeURIComponent(driveId) + '/preview';
  }

  function openArtPreviewModal(url, returnFocus){
    var existing = document.querySelector('.rumble-art-preview-backdrop');
    if (existing) existing.remove();

    var previewUrl = artPreviewEmbedUrl(url);
    var imageUrl = directImageUrl(url);
    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop rumble-art-preview-backdrop';
    backdrop.innerHTML =
      '<section class="rumble-dialog rumble-art-preview-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-art-preview-title" tabindex="-1">' +
        '<header><h2 id="rumble-art-preview-title">Design Preview</h2></header>' +
        '<div class="rumble-art-preview-body">' +
          (imageUrl
            ? '<img src="' + escapeHtml(imageUrl) + '" alt="Design preview">'
            : '<iframe src="' + escapeHtml(previewUrl) + '" title="Design preview" loading="eager"></iframe>') +
        '</div>' +
        '<footer>' +
          '<button type="button" data-rumble-dialog-close>Close</button>' +
        '</footer>' +
      '</section>';

    function close(){
      backdrop.remove();
      document.removeEventListener('keydown', onKeydown);
      if (returnFocus) returnFocus.focus();
    }

    function onKeydown(event){
      if (event.key === 'Escape') event.preventDefault();
    }

    backdrop.addEventListener('click', function(event){
      if (event.target.closest('[data-rumble-dialog-close]')) close();
    });
    document.addEventListener('keydown', onKeydown);
    document.body.appendChild(backdrop);
    var dialog = backdrop.querySelector('.rumble-art-preview-dialog');
    if (dialog) dialog.focus();
  }

  function normalizeArtLinks(text){
    var seen = {};
    return String(text || '').split(/[\r\n,]+/).map(function(url){
      return url.trim();
    }).filter(function(url){
      if (!url || seen[url]) return false;
      seen[url] = true;
      return true;
    }).map(function(url){
      return {
        url: url,
        drive_id: driveIdFromUrl(url),
        type: url.indexOf('/folders/') !== -1 ? 'folder' : 'file'
      };
    });
  }

  function updateArtButton(row){
    var hidden = row.querySelector('[data-rumble-art-links]');
    var button = row.querySelector('[data-rumble-art-button]');
    if (!hidden || !button) return;
    var links = parseArtLinks(hidden.value);
    var count = links.length;
    var first = links[0] || {};
    var driveId = first.drive_id || driveIdFromUrl(first.url || '');
    var thumbnail = count && driveId && first.type !== 'folder'
      ? 'https://drive.google.com/thumbnail?id=' + encodeURIComponent(driveId) + '&sz=w120'
      : directImageUrl(first.url || '');
    if (count && thumbnail) {
      button.innerHTML = '<img src="' + thumbnail.replace(/"/g, '&quot;') + '" alt="">';
      button.setAttribute('aria-label', count === 1 ? 'Edit design link' : 'Edit ' + count + ' design links');
    } else {
      button.textContent = count ? 'Design ' + count : 'Design';
      button.setAttribute('aria-label', count ? 'Edit design links' : 'Add design links');
    }
    button.classList.toggle('has-art', count > 0);
    button.classList.toggle('has-thumbnail', count > 0 && !!thumbnail);
  }

  function openArtDialog(row){
    var hidden = row.querySelector('[data-rumble-art-links]');
    if (!hidden) return;
    var existing = document.querySelector('.rumble-art-dialog-backdrop');
    if (existing) existing.remove();

    var links = parseArtLinks(hidden.value);
    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop rumble-art-dialog-backdrop';
    backdrop.innerHTML =
      '<section class="rumble-dialog rumble-art-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-art-dialog-title" tabindex="-1">' +
        '<header><h2 id="rumble-art-dialog-title">Line Item Design</h2></header>' +
        '<div class="rumble-art-dialog-body">' +
          '<label>Design links<textarea rows="6" data-rumble-art-dialog-input placeholder="Paste one Google Drive or image link per line"></textarea></label>' +
          '<p class="rumble-art-dialog-message" data-rumble-art-dialog-message hidden></p>' +
        '</div>' +
        '<footer>' +
          '<button type="button" data-rumble-art-preview>Preview</button>' +
          '<button type="button" data-rumble-dialog-secondary data-rumble-art-clear>Clear</button>' +
          '<button type="button" data-rumble-art-save>Save</button>' +
          '<button type="button" data-rumble-dialog-secondary data-rumble-dialog-close>Cancel</button>' +
        '</footer>' +
      '</section>';
    document.body.appendChild(backdrop);

    var textarea = backdrop.querySelector('[data-rumble-art-dialog-input]');
    var message = backdrop.querySelector('[data-rumble-art-dialog-message]');
    textarea.value = links.map(function(item){ return item.url || ''; }).filter(Boolean).join('\n');
    document.dispatchEvent(new CustomEvent('rumble:art-dialog', { detail: { backdrop: backdrop, textarea: textarea } }));

    function setMessage(text){
      if (!message) return;
      message.textContent = text || '';
      message.hidden = !text;
    }

    function close(){
      backdrop.remove();
      var button = row.querySelector('[data-rumble-art-button]');
      if (button) button.focus();
    }

    backdrop.addEventListener('click', function(event){
      if (event.target.closest('[data-rumble-dialog-close]')) {
        close();
        return;
      }
      if (event.target.closest('[data-rumble-art-clear]')) {
        textarea.value = '';
        textarea.focus();
        return;
      }
      if (event.target.closest('[data-rumble-art-preview]')) {
        var previewUrl = firstArtPreviewUrl(textarea.value);
        if (!previewUrl) {
          setMessage('Enter a design URL to preview.');
          textarea.focus();
          return;
        }
        openArtPreviewModal(previewUrl, event.target.closest('[data-rumble-art-preview]'));
        setMessage('');
        return;
      }
      if (event.target.closest('[data-rumble-art-save]')) {
        hidden.value = JSON.stringify(normalizeArtLinks(textarea.value));
        updateArtButton(row);
        var form = row.closest('form');
        if (form) syncDynamicItemRows(form);
        close();
      }
    });
    backdrop.addEventListener('keydown', function(event){
      if (event.key === 'Escape') event.preventDefault();
    });
    var dialog = backdrop.querySelector('.rumble-art-dialog');
    if (dialog) dialog.focus();
    textarea.focus();
  }

  function syncDynamicItemRows(form){
    // Moving a focused textarea can fire change before insertBefore finishes.
    // Do not remove or renumber rows while the drag placeholder is active.
    if (form.querySelector('.rumble-items-table.is-reordering')) return;
    var rows = itemRows(form);
    if (!rows.length) return;
    var last = rows[rows.length - 1];
    if (rowHasData(last)) {
      last.parentElement.appendChild(cloneItemRow(last));
      rows = itemRows(form);
    }
    for (var i = rows.length - 2; i >= 0; i--) {
      if (!rowHasData(rows[i])) rows[i].remove();
    }
    renumberItemRows(form);
    updateOrderTotals(form);
  }

  function updateOrderTotals(form){
    if (!form) return;
    var totalPieces = 0;
    var merchandiseTotal = 0;
    var taxTotal = 0;

    form.querySelectorAll('.rumble-items-row:not(.rumble-items-head)').forEach(function(row){
      if (row.classList.contains('is-separator')) return;
      var qtyInput = row.querySelector('[data-rumble-qty]');
      var priceInput = row.querySelector('[data-rumble-price]');
      var qty = parseInt(digitsOnly(qtyInput ? qtyInput.value : ''), 10) || 0;
      var price = moneyFromInput(priceInput ? priceInput.value : '');
      var billableQty = qty || (price !== 0 ? 1 : 0);
      var subtotal = billableQty * price;
      totalPieces += qty;
      merchandiseTotal += subtotal;
      if (row.querySelector('[data-rumble-sales-tax]:checked')) taxTotal += subtotal * taxRate();
    });

    var subTotalInput = form.querySelector('[data-rumble-sub-total]');
    var taxInput = form.querySelector('[data-rumble-tax-total]');
    var grandInput = form.querySelector('[data-rumble-grand-total]');
    var shippingFee = moneyFromInput((form.querySelector('[name="shipping_fee"]') || {}).value);
    var grandTotal = merchandiseTotal + shippingFee + taxTotal;

    var pieces = form.querySelector('[data-rumble-total-pieces]');
    if (pieces) pieces.textContent = String(totalPieces);
    if (subTotalInput) subTotalInput.value = formatUsd(merchandiseTotal);
    if (taxInput) taxInput.value = formatUsd(taxTotal);
    if (grandInput) grandInput.value = formatUsd(grandTotal);
  }

  function syncShippingFromBilling(form){
    var pairs = [
      ['company', 'ship_to'],
      ['billing_street', 'shipping_street'],
      ['billing_city', 'shipping_city'],
      ['billing_state', 'shipping_state'],
      ['billing_zip', 'shipping_zip']
    ];

    pairs.forEach(function(pair){
      var billing = form.querySelector('[name="' + pair[0] + '"]');
      var shipping = form.querySelector('[name="' + pair[1] + '"]');
      if (billing && shipping) shipping.value = billing.value;
    });
  }

  function sameAsBillingIsChecked(form){
    return !!form.querySelector('[name="same_as_billing"]:checked');
  }

  function isBillingField(field){
    return /^(company|billing_)/.test(field.getAttribute('name') || '');
  }

  function isShippingField(field){
    return /^(ship_to|shipping_)/.test(field.getAttribute('name') || '');
  }

  function setShippingReadonly(form, readonly){
    ['ship_to', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip'].forEach(function(name){
      var field = form.querySelector('[name="' + name + '"]');
      if (!field) return;
      field.disabled = readonly;
    });
  }

  function setFieldValue(form, name, value){
    var field = form.querySelector('[name="' + name + '"]');
    if (!field) return;
    field.value = value || '';
    if (field.matches('[data-rumble-phone]')) formatPhone(field);
  }

  function applyCustomerLookupResult(form, customer){
    if (!customer) return;
    [
      'company',
      'buyer_first',
      'buyer_last',
      'billing_street',
      'billing_city',
      'billing_state',
      'billing_zip',
      'phone',
      'email'
    ].forEach(function(name){
      setFieldValue(form, name, customer[name] || '');
    });

    var emailValues = String(customer.email || '').split(',').map(function(email){ return email.trim(); }).filter(Boolean);
    setFieldValue(form, 'email', emailValues.shift() || '');
    form.querySelectorAll('[data-rumble-email-remove]').forEach(function(button){ button.closest('.rumble-email-row').remove(); });
    emailValues.forEach(function(email){
      var add = form.querySelector('[data-rumble-email-add]');
      if (add) add.click();
      var fields = form.querySelectorAll('[data-rumble-email-input]');
      if (fields.length) fields[fields.length - 1].value = email;
    });
    var same = form.querySelector('[name="same_as_billing"]');
    if (same) same.checked = true;
    syncShippingFromBilling(form);
    setShippingReadonly(form, true);
    form.dispatchEvent(new CustomEvent('rumble:customer-selected', {bubbles: true, detail: customer}));
  }

  function customerLookupLabel(customer){
    var name = [customer.buyer_first || '', customer.buyer_last || ''].join(' ').trim();
    var primary = customer.company || name || customer.label || '';
    var secondary = customer.company && name ? name : '';
    if (secondary && customer.order_number) secondary += ' - #' + customer.order_number;
    else if (customer.order_number) secondary = '#' + customer.order_number;
    return {primary: primary, secondary: secondary};
  }

  function setupCustomerLookup(form){
    var fields = Array.prototype.slice.call(form.querySelectorAll('[data-rumble-customer-lookup]'));
    if (!fields.length || !window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;

    var box = document.createElement('div');
    box.className = 'rumble-customer-lookup';
    box.hidden = true;
    form.appendChild(box);

    var timer = null;
    var controller = null;
    var activeField = null;

    function close(){
      box.hidden = true;
      box.innerHTML = '';
    }

    function positionBox(field){
      var formRect = form.getBoundingClientRect();
      var rect = field.getBoundingClientRect();
      box.style.left = (rect.left - formRect.left) + 'px';
      box.style.top = (rect.bottom - formRect.top + 4) + 'px';
      box.style.width = rect.width + 'px';
    }

    function draw(results){
      if (!activeField) return;
      if (!results.length) {
        close();
        return;
      }
      box.innerHTML = results.map(function(customer, index){
        var label = customerLookupLabel(customer);
        return '<button type="button" data-index="' + index + '">' +
          '<strong>' + escapeHtml(label.primary) + '</strong>' +
          (label.secondary ? '<span>' + escapeHtml(label.secondary) + '</span>' : '') +
        '</button>';
      }).join('');
      box._rumbleResults = results;
      positionBox(activeField);
      box.hidden = false;
    }

    function search(field){
      var term = field.value.trim();
      if (term.length < 2) {
        close();
        return;
      }
      if (controller) controller.abort();
      controller = new AbortController();
      var url = new URL(rumbleData.ajax);
      url.searchParams.set('action', 'rumble_customer_lookup');
      url.searchParams.set('nonce', rumbleData.nonce);
      url.searchParams.set('term', term);

      window.RumbleBusy.fetch(url.toString(), {credentials: 'same-origin', signal: controller.signal})
        .then(function(response){ return response.json(); })
        .then(function(json){
          if (!json || !json.success) throw json;
          draw((json.data && json.data.results) || []);
        })
        .catch(function(error){
          if (error && error.name === 'AbortError') return;
          close();
        });
    }

    fields.forEach(function(field){
      field.addEventListener('input', function(){
        activeField = field;
        window.clearTimeout(timer);
        timer = window.setTimeout(function(){ search(field); }, 220);
      });
      field.addEventListener('focus', function(){
        activeField = field;
        if (field.value.trim().length >= 2) search(field);
      });
      field.addEventListener('keydown', function(event){
        if (event.key === 'Escape') close();
        if (event.key === 'ArrowDown' && !box.hidden) {
          var first = box.querySelector('button');
          if (first) {
            event.preventDefault();
            first.focus();
          }
        }
      });
    });

    box.addEventListener('click', function(event){
      var button = event.target.closest('button[data-index]');
      if (!button) return;
      var result = (box._rumbleResults || [])[parseInt(button.dataset.index, 10)];
      applyCustomerLookupResult(form, result);
      close();
    });

    box.addEventListener('keydown', function(event){
      if (event.key === 'Escape') {
        close();
        if (activeField) activeField.focus();
        return;
      }
      if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
      event.preventDefault();
      var buttons = Array.prototype.slice.call(box.querySelectorAll('button'));
      var index = buttons.indexOf(document.activeElement);
      var next = event.key === 'ArrowDown' ? index + 1 : index - 1;
      if (next < 0) next = buttons.length - 1;
      if (next >= buttons.length) next = 0;
      if (buttons[next]) buttons[next].focus();
    });

    document.addEventListener('click', function(event){
      if (!event.target.closest('.rumble-customer-lookup') && !event.target.closest('[data-rumble-customer-lookup]')) {
        close();
      }
    });

    window.addEventListener('resize', function(){
      if (!box.hidden && activeField) positionBox(activeField);
    });
  }

  function syncVendorName(select){
    var selected = select.options[select.selectedIndex];
    var row = select.closest('.rumble-items-row');
    var vendorName = row ? row.querySelector('[data-rumble-vendor-name]') : null;
    if (vendorName) vendorName.value = selected ? (selected.getAttribute('data-name') || '') : '';
  }

  function setVendorSelectLabels(select, mode){
    Array.prototype.forEach.call(select.options, function(option){
      if (!option.value) return;
      var name = option.getAttribute('data-name') || option.textContent;
      option.textContent = mode === 'names' ? name : option.value;
    });
  }

  function collapseVendorSelect(select){
    if (!select.value) {
      setVendorSelectLabels(select, 'names');
      return;
    }
    setVendorSelectLabels(select, 'names');
    select.options[select.selectedIndex].textContent = select.value;
  }

  function setupCustomerInfoForm(form){
    form.addEventListener('input', function(event){
      var target = event.target;
      if (!(target instanceof HTMLInputElement)) return;
      if (target.matches('[data-rumble-phone]')) formatPhone(target);
      if (target.matches('[data-rumble-number-only]')) target.value = digitsOnly(target.value);
    });
  }

  function setupNewOrderForm(form){
    var section = form.closest('.rumble-order-screen');
    var orderInput = form.querySelector('[name="woocommerce_order_number"]');

    window.setInterval(function(){
      if (form.dataset.rumbleSaving !== '1') saveNewOrder(form, 'auto', null, true);
    }, 5 * 60 * 1000);

    if (section) {
      section.querySelectorAll('[data-rumble-order-action]').forEach(function(button){
        button.addEventListener('click', function(){
          saveNewOrder(form, button.getAttribute('data-rumble-order-action') || 'auto', button);
        });
      });
    }

    form.addEventListener('input', function(event){
      var target = event.target;
      if (!(target instanceof HTMLInputElement) && !(target instanceof HTMLTextAreaElement)) return;

      if (target.matches('[data-rumble-description]')) {
        resizeDescription(target);
      }

      if (target.matches('[data-rumble-phone]')) {
        formatPhone(target);
        return;
      }

      if (target.matches('[data-rumble-number-only]')) {
        target.value = digitsOnly(target.value);
      }

      if (target.matches('[data-rumble-currency]')) {
        target.value = decimalOnly(target.value, target.matches('[data-rumble-price]'));
      }

      if (target.form && sameAsBillingIsChecked(target.form) && isBillingField(target)) {
        syncShippingFromBilling(target.form);
      }

      var row = target.closest('.rumble-items-row');
      if (row && (target.matches('[data-rumble-size-qty]') || target.matches('[data-rumble-qty]') || target.matches('[data-rumble-price]'))) {
        updateLineTotal(row);
      }
      if (row && !row.classList.contains('rumble-items-head')) {
        syncDynamicItemRows(form);
      }

      if (target.matches('[name="shipping_fee"]')) {
        updateOrderTotals(form);
      }

      if (target.matches('[data-rumble-vendor]')) {
        syncVendorName(target);
        collapseVendorSelect(target);
      }
    });

    form.addEventListener('click', function(event){
      var addSeparator = event.target.closest('[data-rumble-add-separator]');
      if (addSeparator) {
        var source = addSeparator.closest('.rumble-items-row');
        if (!source) return;
        var heading = cloneItemRow(source);
        source.after(heading);
        setSeparatorRow(heading);
        syncDynamicItemRows(form);
        heading.querySelector('[data-rumble-description]').focus();
        return;
      }
      var rowAction = event.target.closest('[data-rumble-delete-row], [data-rumble-duplicate-row]');
      if (rowAction) {
        var actionRow = rowAction.closest('.rumble-items-row');
        if (!actionRow) return;
        if (rowAction.matches('[data-rumble-duplicate-row]')) {
          openDuplicateDialog(actionRow);
          return;
        }
        showRumbleConfirm('Delete this line item?', 'Delete Line Item', 'Yes', 'No').then(function(answer){
          if (answer === 'yes') deleteItemRow(actionRow);
        });
        return;
      }

      var button = event.target.closest('[data-rumble-art-button]');
      if (!button) return;
      var row = button.closest('.rumble-items-row');
      if (!row) return;
      openArtDialog(row);
    });

    form.addEventListener('pointerdown', function(event){
      var target = event.target;
      if (target instanceof HTMLSelectElement && target.matches('[data-rumble-vendor]')) {
        setVendorSelectLabels(target, 'names');
      }
    });

    form.addEventListener('focusin', function(event){
      var target = event.target;
      if (target instanceof HTMLSelectElement && target.matches('[data-rumble-vendor]')) {
        setVendorSelectLabels(target, 'names');
      }
    });

    form.addEventListener('blur', function(event){
      var target = event.target;
      if (!(target instanceof HTMLInputElement)) return;

      if (target.matches('[data-rumble-phone]') && target.value && !/^\d{3}-\d{3}-\d{4}$/.test(target.value)) {
        target.setCustomValidity('Use xxx-xxx-xxxx format.');
        target.reportValidity();
      } else if (target.matches('[data-rumble-phone]')) {
        target.setCustomValidity('');
      }

      if (target.matches('[data-rumble-currency]')) {
        target.value = formatUsd(moneyFromInput(target.value));
        var row = target.closest('.rumble-items-row');
        if (row) updateLineTotal(row);
        else updateOrderTotals(form);
      }
    }, true);

    form.addEventListener('change', function(event){
      var target = event.target;
      if (!(target instanceof HTMLElement)) return;

      if (target.matches('[data-rumble-decor-option]')) syncDecorMethods(target.closest('[data-rumble-decor]'));

      if (target.matches('[name="same_as_billing"]')) {
        if (target.checked) syncShippingFromBilling(form);
        setShippingReadonly(form, target.checked);
      }

      if (target.form && sameAsBillingIsChecked(target.form) && isBillingField(target)) {
        syncShippingFromBilling(target.form);
      }

      if (target.form && sameAsBillingIsChecked(target.form) && isShippingField(target)) {
        syncShippingFromBilling(target.form);
      }

      if (target.matches('[data-rumble-sales-tax]')) {
        var row = target.closest('.rumble-items-row');
        if (row) updateLineTotal(row);
      }

      if (target.matches('[data-rumble-vendor]')) {
        syncVendorName(target);
        collapseVendorSelect(target);
      }
      var row = target.closest('.rumble-items-row');
      if (row && !row.classList.contains('rumble-items-head')) {
        syncDynamicItemRows(form);
      }
    });

    form.addEventListener('focusout', function(event){
      var target = event.target;
      if (target instanceof HTMLSelectElement && target.matches('[data-rumble-vendor]')) {
        collapseVendorSelect(target);
      }
    });

    var quoteToggle = form.elements.namedItem('is_quote');
    var artApprovalToggle = form.elements.namedItem('art_approval');
    [quoteToggle, artApprovalToggle].forEach(function(toggle){
      if (!toggle) return;
      toggle.addEventListener('change', function(){
        if (!toggle.checked) return;
        var other = toggle === quoteToggle ? artApprovalToggle : quoteToggle;
        if (other) other.checked = false;
      });
    });

    form.addEventListener('submit', function(event){
      event.preventDefault();
      saveNewOrder(form, 'auto', null);
    });

    if (orderInput) orderInput.readOnly = true;
    ['sub_total', 'tax', 'shipping_fee', 'grand_total'].forEach(function(name){
      var input = form.querySelector('[name="' + name + '"]');
      if (input) input.readOnly = true;
    });
    form.querySelectorAll('[data-rumble-size-qty], [data-rumble-price]').forEach(function(input){
      input.readOnly = false;
      input.disabled = false;
      input.removeAttribute('readonly');
      input.removeAttribute('disabled');
    });
    form.querySelectorAll('[data-rumble-vendor]').forEach(collapseVendorSelect);
    form.querySelectorAll('[data-rumble-description]').forEach(resizeDescription);
    form.querySelectorAll('.rumble-items-row:not(.rumble-items-head)').forEach(updateArtButton);
    itemRows(form).forEach(function(row){
      if ((row.querySelector('[data-rumble-row-type]') || {}).value === 'separator') setSeparatorRow(row);
    });
    setupItemRowDragging(form);
    setupCustomerLookup(form);
    if (sameAsBillingIsChecked(form)) syncShippingFromBilling(form);
    setShippingReadonly(form, sameAsBillingIsChecked(form));
    syncDynamicItemRows(form);
    updateOrderTotals(form);
  }

  function collectOrderData(form, intent){
    var data = { intent: intent, items: {} };
    if (sameAsBillingIsChecked(form)) syncShippingFromBilling(form);
    var formData = new FormData(form);
    // Disabled shipping controls still need to be included in the order payload.
    ['ship_to', 'shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip'].forEach(function(name){
      var field = form.querySelector('[name="' + name + '"]');
      if (field) formData.set(name, field.value);
    });
    formData.forEach(function(value, key){
      var itemMatch = key.match(/^items\[(\d+)\]\[([^\]]+)\]$/);
      if (itemMatch) {
        if (!data.items[itemMatch[1]]) data.items[itemMatch[1]] = {};
        data.items[itemMatch[1]][itemMatch[2]] = value;
      } else {
        data[key] = value;
      }
    });
    var emailInputs = form.querySelectorAll('[data-rumble-email-input]');
    if (emailInputs.length) {
      data.email = Array.from(emailInputs).map(function(input){ return input.value.trim(); }).filter(Boolean).join(', ');
      delete data['email_extra[]'];
    }
    form.querySelectorAll('input[type="checkbox"]').forEach(function(input){
      if (!input.name || /^items\[\d+\]\[[^\]]+\]$/.test(input.name)) return;
      data[input.name] = input.checked ? '1' : '';
    });
    var fulfillment = form.querySelector('input[name="fulfillment_method"]:checked');
    data.pickup = fulfillment && fulfillment.value === 'pickup' ? '1' : '';
    data.ship = fulfillment && fulfillment.value === 'ship' ? '1' : '';
    data.deliver = fulfillment && fulfillment.value === 'deliver' ? '1' : '';
    data.items = Object.keys(data.items).sort(function(a, b){ return parseInt(a, 10) - parseInt(b, 10); }).map(function(key){
      return data.items[key];
    });
    return data;
  }

  function setActionBusy(button, busy){
    if (!button) return;
    if (busy) {
      button.dataset.rumbleOriginalText = button.textContent;
      button.textContent = 'Saving...';
      button.disabled = true;
      setRumbleBusy(true);
    } else {
      button.textContent = button.dataset.rumbleOriginalText || button.textContent;
      button.disabled = false;
      setRumbleBusy(false);
    }
  }

  function saveNewOrder(form, intent, button, autosave){
    if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) {
      showRumbleDialog('Rumble order saving is not available on this page.', 'Unable to Save');
      return;
    }
    if (form.dataset.rumbleSaving === '1') return;
    var emailFields = form.querySelectorAll('[data-rumble-email-input]');
    for (var i = 0; i < emailFields.length; i++) {
      if (!emailFields[i].reportValidity()) return;
    }
    var payload = collectOrderData(form, intent);
    if (autosave) payload.rumble_autosave = '1';
    if (payload.ship) {
      var missing = [];
      [['shipping_street', 'Street'], ['shipping_city', 'City'], ['shipping_state', 'State'], ['shipping_zip', 'ZIP']].forEach(function(field){
        if (!String(payload[field[0]] || '').trim()) missing.push(field[1]);
      });
      if (missing.length) {
        showRumbleDialog(
          'Please complete the shipping address before saving.' + (sameAsBillingIsChecked(form) ? ' Update the billing address or uncheck Same as Billing to enter a different shipping address.' : ''),
          'Shipping Address Required',
          missing
        );
        return;
      }
    }

    form.dataset.rumbleSaving = '1';
    setActionBusy(button, true);
    var body = new URLSearchParams();
    body.set('action', 'rumble_save_new_order');
    body.set('nonce', rumbleData.nonce);
    body.set('payload', JSON.stringify(payload));

    window.RumbleBusy.fetch(rumbleData.ajax, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
      body: body.toString()
    })
      .then(function(response){
        return response.json().then(function(json){
          if (!response.ok || !json.success) throw json;
          return json;
        });
      })
      .then(function(json){
        var orderInput = form.querySelector('[name="woocommerce_order_number"]');
        if (orderInput && json.data && json.data.order_id) orderInput.value = json.data.order_id;
        revealNewOrderPanels(form, json.data && json.data.order_id);
        var dateInput = form.querySelector('[name="order_date"]');
        if (dateInput && json.data && json.data.order_date && !dateInput.value) dateInput.value = json.data.order_date;
        var missing = json.data && Array.isArray(json.data.missing_requirements) ? json.data.missing_requirements : [];
        if (missing.length) {
          if (json.data.order_id && window.history && window.history.replaceState) {
            var editUrl = new URL(window.location.href);
            editUrl.searchParams.set('order_id', json.data.order_id);
            window.history.replaceState({}, '', editUrl.toString());
          }
          var isArtApproval = json.data && json.data.status === 'art-approval';
          showRumbleDialog(
            isArtApproval
              ? 'Design Approval saved. You can continue adding order details here while the design is being reviewed.'
              : 'Draft saved. Complete the missing details below, then change the status when you are ready.',
            isArtApproval ? 'Design Approval Saved' : 'Draft Saved',
            missing
          );
          return;
        }
        if (autosave) {
          return;
        }
        if (json.data && json.data.order_id) {
          var detailUrl = new URL('/rumble/order-details/', window.location.origin);
          detailUrl.searchParams.set('order_id', json.data.order_id);
          window.location.href = detailUrl.toString();
          return;
        }
        showRumbleDialog((json.data && json.data.message) || 'Order saved.', 'Saved');
      })
      .catch(function(error){
        if (!autosave) showRumbleDialog('We could not save this order right now. Please try again.', 'Order Not Saved');
      })
      .finally(function(){
        form.dataset.rumbleSaving = '0';
        setActionBusy(button, false);
      });
  }

  function revealNewOrderPanels(form, orderId){
    if (!orderId) return;
    var section = form.closest('.rumble-order-screen');
    if (!section) return;

    var notesPanel = section.querySelector('[data-rumble-new-order-notes-panel]');
    if (notesPanel) {
      notesPanel.hidden = false;
      var noteForm = notesPanel.querySelector('.rumble-note-form');
      if (noteForm) noteForm.dataset.rumbleOrderId = orderId;
    }

    var todoPanel = section.querySelector('[data-rumble-new-order-todo-panel]');
    if (todoPanel) {
      todoPanel.hidden = false;
      var todoForm = todoPanel.querySelector('.rumble-todo-form');
      if (todoForm) todoForm.dataset.rumbleOrderId = orderId;
    }
  }

  function setupSearch(input){
    var box = document.getElementById(input.getAttribute('aria-controls') || '');
    if (!box) return;
    var invoiceSearch = input.getAttribute('data-rumble-search-action') === 'rumble_invoice_search';
    var tbody = box.querySelector('tbody');
    var timer = null;
    var controller = null;
    var requestVersion = 0;

    function setOpen(open){
      box.hidden = !open;
      input.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function clearResults(){
      if (tbody) tbody.innerHTML = '';
      setOpen(false);
    }

    function drawResults(results){
      if (!tbody) return;
      tbody.innerHTML = '';
      if (!results.length) {
        var empty = document.createElement('tr');
        empty.className = 'is-empty';
        empty.innerHTML = '<td colspan="5">No matching ' + (invoiceSearch ? 'invoices' : 'orders') + '</td>';
        tbody.appendChild(empty);
        setOpen(true);
        return;
      }

      results.forEach(function(item){
        var row = document.createElement('tr');
        row.tabIndex = 0;
        // Repeat-search results start a new order from the completed source order.
        row.dataset.url = item.repeat_url || item.url || '';
        row.innerHTML =
          '<td>' + (item.order_number ? '#' + escapeHtml(item.order_number) : escapeHtml(item.type || '')) + '</td>' +
          '<td>' + escapeHtml(item.customer || '') + '</td>' +
          '<td>' + escapeHtml(item.job_name || '') + '</td>' +
          '<td>' + escapeHtml(item.status || '') + '</td>' +
          '<td>' + escapeHtml(item.due_date || '') + '</td>';
        tbody.appendChild(row);
      });
      setOpen(true);
    }

    function runSearch(){
      var term = input.value.trim();
      var version = ++requestVersion;
      if (controller) controller.abort();
      if (term.length < 2) {
        clearResults();
        return;
      }
      if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;
      controller = new AbortController();
      var url = new URL(rumbleData.ajax);
      url.searchParams.set('action', input.getAttribute('data-rumble-search-action') || 'rumble_search');
      url.searchParams.set('nonce', rumbleData.nonce);
      url.searchParams.set('term', term);
      if (invoiceSearch) copyInvoiceFilters(url);

      setRumbleBusyNow();
      window.RumbleBusy.fetch(url.toString(), {credentials: 'same-origin', signal: controller.signal})
        .then(function(response){ return response.json(); })
        .then(function(json){
          if (!json || !json.success) throw json;
          if (version !== requestVersion) return;
          drawResults((json.data && json.data.results) || []);
        })
        .catch(function(error){
          if (version !== requestVersion || (error && error.name === 'AbortError')) return;
          if (tbody) tbody.innerHTML = '<tr class="is-empty"><td colspan="5">Search could not finish. Please try again.</td></tr>';
          setOpen(true);
        })
        .finally(function(){ setRumbleBusy(false); });
    }

    function copyInvoiceFilters(url){
      var current = new URL(window.location.href);
      if (!current.searchParams.has('invoice_filters')) return;
      current.searchParams.forEach(function(value, key){
        if (['invoice_filters', 'from', 'to'].indexOf(key) !== -1 || /^payment_status\[\d*\]$/.test(key)) {
          url.searchParams.append(key, value);
        }
      });
    }

    function openSearchResultsPage(){
      var term = input.value.trim();
      if (term.length < 2) return;
      var url = new URL('/rumble/status-details/', window.location.origin);
      url.searchParams.set('status', 'search_results');
      if (input.getAttribute('data-rumble-search-action') === 'rumble_completed_order_search') {
        url = new URL('/rumble/repeats/', window.location.origin);
      }
      if (invoiceSearch) {
        url = new URL('/rumble/invoice/', window.location.origin);
        copyInvoiceFilters(url);
      }
      url.searchParams.set('q', term);
      window.clearTimeout(timer);
      requestVersion++;
      if (controller) controller.abort();
      setRumbleBusyNow();
      window.location.href = url.toString();
    }

    input.addEventListener('input', function(){
      window.clearTimeout(timer);
      requestVersion++;
      if (controller) controller.abort();
      clearResults();
      timer = window.setTimeout(runSearch, 180);
    });

    input.addEventListener('keydown', function(event){
      if (event.key === 'Enter') {
        event.preventDefault();
        openSearchResultsPage();
        return;
      }
      if (event.key === 'Escape') clearResults();
      if (event.key === 'ArrowDown' && tbody && tbody.querySelector('tr[data-url]')) {
        event.preventDefault();
        tbody.querySelector('tr[data-url]').focus();
      }
    });

    box.addEventListener('click', function(event){
      var row = event.target.closest('tr[data-url]');
      if (row && row.dataset.url) {
        setRumbleBusyNow();
        window.location.href = row.dataset.url;
      }
    });

    box.addEventListener('keydown', function(event){
      var row = event.target.closest('tr[data-url]');
      if (!row) return;
      if (event.key === 'Enter' && row.dataset.url) {
        event.preventDefault();
        setRumbleBusyNow();
        window.location.href = row.dataset.url;
      }
      if (event.key === 'Escape') {
        clearResults();
        input.focus();
      }
    });

    document.addEventListener('click', function(event){
      if (!event.target.closest('.rumble-search, .rumble-repeat-search')) clearResults();
    });
  }

  // Popup customer search results point at an individual customer details
  // element inside the combined production order. Open it before scrolling.
  function openPopupCustomerTarget(){
    var hash = window.location.hash;
    if (!/^#customer-\d+$/.test(hash)) return;
    var target = document.getElementById(hash.slice(1));
    if (!target) return;
    target.open = true;
    window.setTimeout(function(){ target.scrollIntoView({block:'start', behavior:'smooth'}); }, 80);
  }

  function escapeHtml(value){
    return String(value).replace(/[&<>"']/g, function(char){
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char];
    });
  }

  openPopupCustomerTarget();

  function setupNoteForm(form){
    form.addEventListener('submit', function(event){
      event.preventDefault();
      if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;

      var textarea = form.querySelector('[name="note"]');
      var button = form.querySelector('button[type="submit"]');
      var note = textarea ? textarea.value.trim() : '';
      if (!note) {
        if (textarea) textarea.focus();
        return;
      }

      if (button) button.disabled = true;
      var body = new URLSearchParams();
      var invoiceId = form.dataset.rumbleInvoiceId || '';
      body.set('action', invoiceId ? 'rumble_add_invoice_note' : 'rumble_add_order_note');
      body.set('nonce', rumbleData.nonce);
      body.set(invoiceId ? 'invoice_id' : 'order_id', invoiceId || form.dataset.rumbleOrderId || '');
      body.set('note', note);
      body.set('note_type', (form.querySelector('[name="note_type"]') || {}).value || 'private');

      window.RumbleBusy.fetch(rumbleData.ajax, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: body.toString()
      })
        .then(function(response){
          return response.json().then(function(json){
            if (!response.ok || !json.success) throw json;
            return json;
          });
        })
        .then(function(json){
          if (textarea) textarea.value = '';
          prependNote(form, json.data && json.data.note);
        })
        .catch(function(error){
          showRumbleDialog((error && error.data && error.data.message) || 'Error adding note.', 'Note Failed');
        })
        .finally(function(){
          if (button) button.disabled = false;
        });
    });
  }

  function setupTodoForm(form){
    form.addEventListener('submit', function(event){
      event.preventDefault();
      if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;

      var employee = (form.querySelector('[name="employee"]') || {}).value || '';
      var taskSelect = form.querySelector('[name="task"]');
      var task = taskSelect ? taskSelect.value.trim() : '';
      var notesField = form.querySelector('[name="notes"]');
      var notes = notesField ? notesField.value.trim() : '';
      var button = form.querySelector('button[type="submit"]');
      if (!employee) {
        var select = form.querySelector('[name="employee"]');
        if (select) select.focus();
        return;
      }
      if (!task) {
        if (taskSelect) taskSelect.focus();
        return;
      }

      if (button) button.disabled = true;
      var body = new URLSearchParams();
      body.set('action', 'rumble_save_todo_task');
      body.set('nonce', rumbleData.nonce);
      body.set('order_id', form.dataset.rumbleOrderId || '');
      body.set('employee', employee);
      body.set('task', task);
      body.set('notes', notes);

      window.RumbleBusy.fetch(rumbleData.ajax, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: body.toString()
      })
        .then(function(response){
          return response.json().then(function(json){
            if (!response.ok || !json.success) throw json;
            return json;
          });
        })
        .then(function(json){
          if (taskSelect) taskSelect.value = '';
          if (notesField) notesField.value = '';
          prependNote(form, json.data && json.data.note);
          showRumbleDialog((json.data && json.data.message) || 'Task saved.', 'Task Saved');
        })
        .catch(function(error){
          showRumbleDialog((error && error.data && error.data.message) || 'Error saving task.', 'Task Failed');
        })
        .finally(function(){
          if (button) button.disabled = false;
        });
    });
  }

  function setupTodoCompleteForm(form){
    form.addEventListener('submit', function(event){
      event.preventDefault();
      if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;

      var button = form.querySelector('button[type="submit"]');
      if (button) button.disabled = true;
      var body = new URLSearchParams();
      body.set('action', 'rumble_complete_todo_task');
      body.set('nonce', rumbleData.nonce);
      body.set('order_id', form.dataset.rumbleOrderId || '');
      body.set('task_id', form.dataset.rumbleTaskId || '');

      window.RumbleBusy.fetch(rumbleData.ajax, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: body.toString()
      })
        .then(function(response){
          return response.json().then(function(json){
            if (!response.ok || !json.success) throw json;
            return json;
          });
        })
        .then(function(json){
          window.location.href = (json.data && json.data.redirect_url) || '/rumble/';
        })
        .catch(function(error){
          showRumbleDialog((error && error.data && error.data.message) || 'Error completing task.', 'Task Failed');
          if (button) button.disabled = false;
        });
    });
  }

  function prependNote(form, note){
    if (!note) return;
    var scope = form.closest('.rumble-job-detail-screen') || form.closest('.rumble-order-screen') || document;
    var list = form.parentElement ? form.parentElement.querySelector('[data-rumble-note-list]') : null;
    if (!list && scope) list = scope.querySelector('[data-rumble-note-list]');
    if (!list) return;
    var empty = list.querySelector('.rumble-note-empty');
    if (empty) empty.remove();

    var article = document.createElement('article');
    article.className = 'rumble-note ' + (note.customer_note ? 'is-customer' : 'is-private');
    var type = note.type || 'Private note';
    if (!note.customer_note && note.entered_by) {
      type += ' - Entered by ' + note.entered_by;
    }
    article.innerHTML =
      '<header><strong>' + escapeHtml(type) + '</strong><span>' + escapeHtml(note.date || '') + '</span></header>' +
      '<p>' + escapeHtml(note.content || '').replace(/\n/g, '<br>') + '</p>';
    list.insertBefore(article, list.firstChild);
  }

  function detailTimelineFormFor(form){
    var orderId = form.dataset.rumbleOrderId || '';
    var forms = document.querySelectorAll('.rumble-timeline-form');
    for (var i = 0; i < forms.length; i++) {
      if ((forms[i].dataset.rumbleOrderId || '') === orderId) return forms[i];
    }
    return null;
  }

  function statusUpdateButton(form){
    return form.querySelector('[data-rumble-update-order-button]') || form.querySelector('button[type="submit"]');
  }

  function detailUpdateForms(statusForm){
    var forms = [statusForm];
    var timelineForm = detailTimelineFormFor(statusForm);
    if (timelineForm) forms.push(timelineForm);
    return forms;
  }

  function controlSnapshotValue(control){
    if (control.type === 'checkbox' || control.type === 'radio') return control.checked ? '1' : '';
    if (control.tagName === 'SELECT' && control.multiple) {
      return Array.prototype.map.call(control.selectedOptions, function(option){ return option.value; }).join(',');
    }
    return control.value || '';
  }

  function detailUpdateControls(statusForm){
    var controls = [];
    detailUpdateForms(statusForm).forEach(function(form){
      form.querySelectorAll('input, select, textarea').forEach(function(control){
        if (!control.name || control.disabled || control.type === 'hidden' || control.type === 'submit' || control.type === 'button') return;
        if (control.readOnly) return;
        controls.push(control);
      });
    });
    return controls;
  }

  function detailFieldSnapshot(statusForm){
    var values = {};
    detailUpdateControls(statusForm).forEach(function(control, index){
      var key = control.name + ':' + index;
      values[key] = controlSnapshotValue(control);
    });
    return JSON.stringify(values);
  }

  function formatDisplayDate(value){
    if (!value) return 'Not set';
    var parts = String(value).split('-').map(function(part){ return parseInt(part, 10); });
    if (parts.length !== 3 || parts.some(function(part){ return !Number.isFinite(part); })) return 'Not set';
    var date = new Date(parts[0], parts[1] - 1, parts[2]);
    return date.toLocaleDateString(undefined, {month: 'short', day: 'numeric', year: 'numeric'});
  }

  function updateDetailQuickDates(data){
    ['needed_by', 'event_date'].forEach(function(name){
      var target = document.querySelector('[data-rumble-quick-date="' + name + '"]');
      if (target) target.textContent = formatDisplayDate(data && data[name]);
    });
  }

  function shipStationExportId(form){
    return 'rumble-shipstation-export-rumble-' + (form.dataset.rumbleOrderId || '');
  }

  function updateShipStationExport(form, data){
    var formId = shipStationExportId(form);
    if (!formId || formId === 'rumble-shipstation-export-rumble-') return;

    var detailHead = form.closest('.rumble-section-head');
    var existingExportForm = document.getElementById(formId);
    var existingExportButton = form.querySelector('button[form="' + formId + '"]');

    if (!data || !data.show_shipstation_export) {
      if (existingExportButton) existingExportButton.remove();
      if (existingExportForm) existingExportForm.remove();
      return;
    }

    if (!existingExportForm && detailHead && data.shipstation_form_html) {
      var formWrap = document.createElement('div');
      formWrap.innerHTML = data.shipstation_form_html;
      var exportForm = formWrap.firstElementChild;
      if (exportForm) detailHead.insertBefore(exportForm, form);
    }

    if (!existingExportButton && data.shipstation_button_html) {
      var buttonWrap = document.createElement('div');
      buttonWrap.innerHTML = data.shipstation_button_html;
      var exportButton = buttonWrap.firstElementChild;
      var updateButton = statusUpdateButton(form);
      if (exportButton) form.insertBefore(exportButton, updateButton || null);
    }
  }

  function bindOrderActionBlock(root){
    root = root || document;
    root.querySelectorAll('.rumble-status-form').forEach(setupStatusForm);
    root.querySelectorAll('.rumble-status-form').forEach(setupUnsavedDetailGuard);
    setupEditOrderLinks(root);
    setupSendArtApprovalButtons(root);
    setupSendQuoteButtons(root);
    setupFreshBooksButtons(root);
    setupConsolidateSizesButtons(root);
  }

  function replaceOrderActions(form, data){
    if (!data || !data.actions_html) return {replaced: false, form: form};
    var actions = form.closest('[data-rumble-order-actions]');
    if (!actions) return {replaced: false, form: form};

    var wrap = document.createElement('div');
    wrap.innerHTML = data.actions_html;
    var nextActions = wrap.firstElementChild;
    if (!nextActions) return {replaced: false, form: form};

    actions.replaceWith(nextActions);
    bindOrderActionBlock(nextActions);
    return {replaced: true, form: nextActions.querySelector('.rumble-status-form')};
  }

  function saveStatusForm(form, button, notify){
    if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return Promise.reject(new Error('Rumble saving is not available.'));

    var status = (form.querySelector('[name="status"]') || {}).value || '';
    var currentStatus = form.dataset.rumbleCurrentStatus || status;
    var statusChanged = status !== currentStatus;
    var timelineForm = detailTimelineFormFor(form);

    if (button) button.disabled = true;
    setRumbleBusyNow();
    var body = new URLSearchParams();
    body.set('action', 'rumble_update_order_status');
    body.set('nonce', rumbleData.nonce);
    body.set('order_id', form.dataset.rumbleOrderId || '');
    body.set('status', status);
    body.set('status_changed', statusChanged ? '1' : '0');
    ['production_date', 'needed_by', 'event_date'].forEach(function(name){
      body.set(name, timelineForm ? ((timelineForm.querySelector('[name="' + name + '"]') || {}).value || '') : '');
    });

    return window.RumbleBusy.fetch(rumbleData.ajax, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
      body: body.toString()
    })
      .then(function(response){
        return response.json().then(function(json){
          if (!response.ok || !json.success) throw json;
          return json;
        });
      })
      .then(function(json){
        var heading = form.closest('.rumble-section-head');
        var title = heading ? heading.querySelector('h2') : null;
        if (title && json.data && json.data.status_label) title.textContent = json.data.status_label;
        updateDetailQuickDates(json.data || {});
        var replacement = replaceOrderActions(form, json.data || {});
        if (!replacement.replaced) updateShipStationExport(form, json.data || {});
        if (replacement.form) replacement.form.dataset.rumbleSavedSnapshot = detailFieldSnapshot(replacement.form);
        else if (!replacement.replaced) form.dataset.rumbleSavedSnapshot = detailFieldSnapshot(form);
        if (notify) showRumbleDialog((json.data && json.data.message) || 'Order updated.', 'Updated');
        return json;
      })
      .catch(function(error){
        showRumbleDialog((error && error.data && error.data.message) || 'Error updating status.', 'Update Failed');
        throw error;
      })
      .finally(function(){
        if (button) button.disabled = false;
        setRumbleBusy(false);
      });
  }

  function setupStatusForm(form){
    if (form.dataset.rumbleStatusFormBound === '1') return;
    form.dataset.rumbleStatusFormBound = '1';
    var updateButton = statusUpdateButton(form);
    if (updateButton && updateButton.dataset.rumbleStatusBound !== '1') {
      updateButton.dataset.rumbleStatusBound = '1';
      updateButton.addEventListener('click', function(event){
        event.preventDefault();
        saveStatusForm(form, updateButton, true).catch(function(){});
      });
    }

    form.addEventListener('submit', function(event){
      event.preventDefault();
      saveStatusForm(form, updateButton || statusUpdateButton(form), true).catch(function(){});
    });
  }

  document.querySelectorAll('[data-rumble-prospects-dump-toggle]').forEach(function(button){
    button.addEventListener('click', function(){
      var panel = document.querySelector('[data-rumble-prospects-dump]');
      if (!panel) return;
      panel.hidden = !panel.hidden;
      if (!panel.hidden) panel.querySelector('textarea').focus();
    });
  });

  function setupEditOrderLinks(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-edit-order-link]').forEach(function(link){
      if (link.dataset.rumbleEditOrderBound === '1') return;
      link.dataset.rumbleEditOrderBound = '1';
      link.addEventListener('click', function(event){
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (link.target === '_blank' || link.hasAttribute('download')) return;

        var url = link.getAttribute('href') || '';
        if (!url || url.charAt(0) === '#') return;

        event.preventDefault();
        setRumbleBusyNow();
        window.requestAnimationFrame(function(){
          window.location.href = url;
        });
      });
    });
  }

  function rumbleConsolidateQty(counts, sizes){
    counts = counts || {};
    sizes = sizes || Object.keys(counts);
    return sizes.reduce(function(total, size){
      var qty = parseInt(counts[size] || 0, 10);
      return total + (isNaN(qty) ? 0 : qty);
    }, 0);
  }

  function rumbleConsolidateMergeCounts(primary, secondary, sizes){
    primary = primary || {};
    secondary = secondary || {};
    var merged = {};
    sizes.forEach(function(size){
      var a = parseInt(primary[size] || 0, 10);
      var b = parseInt(secondary[size] || 0, 10);
      merged[size] = (isNaN(a) ? 0 : a) + (isNaN(b) ? 0 : b);
    });
    return merged;
  }

  function rumbleConsolidateSizeTable(sizes, counts){
    counts = counts || {};
    var total = rumbleConsolidateQty(counts, sizes);
    if (total < 1) return '';
    var hasUnknown = sizes.indexOf('???') !== -1;
    return '<section class="rumble-consolidate-group">' +
      '<div class="rumble-consolidate-table-wrap"><table class="rumble-consolidate-table">' +
        '<thead><tr>' + sizes.map(function(size){
          return '<th class="' + (size === '???' ? 'is-unknown' : '') + '">' + escapeHtml(size) + '</th>';
        }).join('') + '<th>Total</th></tr></thead>' +
        '<tbody><tr>' + sizes.map(function(size){
          var qty = parseInt(counts[size] || 0, 10);
          qty = isNaN(qty) ? 0 : qty;
          return '<td class="' + (qty > 0 ? 'has-qty' : 'is-zero') + (size === '???' && hasUnknown ? ' is-unknown' : '') + '">' + qty + '</td>';
        }).join('') + '<td class="is-total">' + total + '</td></tr></tbody>' +
      '</table></div>' +
    '</section>';
  }

  function rumbleConsolidateLineCounts(item){
    item = item || {};
    var allSizes = Object.keys(item.adult || {}).concat(Object.keys(item.youth || {}));
    allSizes = allSizes.filter(function(size, pos){ return allSizes.indexOf(size) === pos; });
    return rumbleConsolidateMergeCounts(item.adult, item.youth, allSizes);
  }

  function rumbleConsolidateDisplaySizes(printouts){
    var baseSizes = ['XS', 'S', 'M', 'L', 'XL'];
    var sizeOrder = ['NB', '06M', '6M', '12M', '18M', '24M', '2T', '3T', '4T', '5T', '6T', 'XS', '2XL', '3XL', '4XL', '5XL', '6XL', 'XLT', '2XLT', '3XLT', '4XLT', '5XLT', '6XLT', 'Other', '???'];
    var extraSizes = [];
    printouts.forEach(function(item){
      var counts = rumbleConsolidateLineCounts(item);
      Object.keys(counts).forEach(function(size){
        var qty = parseInt(counts[size] || 0, 10);
        qty = isNaN(qty) ? 0 : qty;
        if (qty < 1 || baseSizes.indexOf(size) !== -1) return;
        if (extraSizes.indexOf(size) === -1) extraSizes.push(size);
      });
    });
    if (!extraSizes.length) extraSizes.push('Other');
    extraSizes.sort(function(a, b){
      var aIndex = sizeOrder.indexOf(a);
      var bIndex = sizeOrder.indexOf(b);
      if (aIndex === -1) aIndex = sizeOrder.length;
      if (bIndex === -1) bIndex = sizeOrder.length;
      if (aIndex !== bIndex) return aIndex - bIndex;
      return String(a).localeCompare(String(b), undefined, {numeric: true});
    });
    return baseSizes.concat(extraSizes);
  }

  function rumbleConsolidatePrintHtml(data){
    var printouts = data && Array.isArray(data.printouts) ? data.printouts : [];
    if (!printouts.length) return '<p class="rumble-consolidate-empty">No line items found for this order.</p>';

    var grandTotal = 0;
    var displaySizes = rumbleConsolidateDisplaySizes(printouts);
    var lines = printouts.map(function(item, index){
      var counts = rumbleConsolidateLineCounts(item);
      var itemTotal = rumbleConsolidateQty(counts, displaySizes);
      grandTotal += itemTotal;
      var details = Array.isArray(item.details) && item.details.length
        ? '<p class="rumble-consolidate-details">' + item.details.map(escapeHtml).join(' | ') + '</p>'
        : '';
      return '<article class="rumble-consolidate-line">' +
        '<header><div>' + (details || '<p class="rumble-consolidate-details">' + escapeHtml(item.title || ('Line Item ' + (index + 1))) + '</p>') + '</div></header>' +
        rumbleConsolidateSizeTable(displaySizes, counts) +
      '</article>';
    }).join('');

    return lines + '<footer class="rumble-consolidate-total"><span>Total Pieces</span><strong>' + grandTotal + '</strong></footer>';
  }

  function showRumbleConsolidateSizesModal(data){
    document.querySelectorAll('.rumble-consolidate-backdrop').forEach(function(node){ node.remove(); });

    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop rumble-consolidate-backdrop';
    backdrop.innerHTML =
      '<div class="rumble-dialog rumble-consolidate-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-consolidate-title" tabindex="-1">' +
        '<header><h2 id="rumble-consolidate-title">Consolidate Sizes</h2></header>' +
        '<div class="rumble-consolidate-body" data-rumble-consolidate-print>' + rumbleConsolidatePrintHtml(data) + '</div>' +
        '<footer>' +
          '<button type="button" data-rumble-dialog-secondary data-rumble-consolidate-close>Close</button>' +
        '</footer>' +
      '</div>';

    function close(){
      backdrop.remove();
      document.removeEventListener('keydown', onKeydown);
    }
    function onKeydown(event){
      if (event.key === 'Escape') event.preventDefault();
    }

    backdrop.addEventListener('click', function(event){
      if (event.target.closest('[data-rumble-consolidate-close]')) close();
    });
    document.addEventListener('keydown', onKeydown);
    document.body.appendChild(backdrop);
    var dialog = backdrop.querySelector('.rumble-consolidate-dialog');
    if (dialog) dialog.focus();
  }

  function setupConsolidateSizesButtons(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-consolidate-sizes]').forEach(function(button){
      if (button.dataset.rumbleConsolidateBound === '1') return;
      button.dataset.rumbleConsolidateBound = '1';
      button.addEventListener('click', function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;
        if (button.disabled) return;

        var original = button.textContent;
        button.disabled = true;
        button.textContent = 'Loading...';

        var body = new URLSearchParams();
        body.set('action', 'rumble_consolidate_sizes');
        body.set('nonce', rumbleData.nonce);
        body.set('order_id', button.getAttribute('data-rumble-order-id') || '');

        window.RumbleBusy.fetch(rumbleData.ajax, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
          body: body.toString()
        })
          .then(function(response){
            return response.json().then(function(json){
              if (!response.ok || !json.success) throw json;
              return json;
            });
          })
          .then(function(json){
            showRumbleConsolidateSizesModal(json.data || {});
          })
          .catch(function(error){
            showRumbleDialog((error && error.data && error.data.message) || 'Unable to consolidate sizes.', 'Consolidate Sizes');
          })
          .finally(function(){
            button.disabled = false;
            button.textContent = original;
          });
      });
    });
  }

  function setupSendQuoteButtons(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-send-quote-button]').forEach(function(button){
      if (button.dataset.rumbleSendQuoteBound === '1') return;
      button.dataset.rumbleSendQuoteBound = '1';
      button.addEventListener('click', function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;
        if (button.disabled) return;

        var original = button.textContent;
        button.disabled = true;
        button.textContent = 'Sending...';

        var body = new URLSearchParams();
        body.set('action', 'rumble_send_order_quote');
        body.set('nonce', rumbleData.nonce);
        body.set('order_id', button.getAttribute('data-rumble-order-id') || '');

        window.RumbleBusy.fetch(rumbleData.ajax, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
          body: body.toString()
        })
          .then(function(response){
            return response.json().then(function(json){
              if (!response.ok || !json.success) throw json;
              return json;
            });
          })
          .then(function(json){
            var form = button.closest('.rumble-status-form');
            var statusSelect = form ? form.querySelector('[name="status"]') : null;
            if (statusSelect && json.data && json.data.status) statusSelect.value = json.data.status;
            var heading = form ? form.closest('.rumble-section-head') : null;
            var title = heading ? heading.querySelector('h2') : null;
            if (title && json.data && json.data.status_label) title.textContent = json.data.status_label;
            showRumbleDialog((json.data && json.data.message) || 'Quote sent.', 'Quote Sent');
          })
          .catch(function(error){
            showRumbleDialog((error && error.data && error.data.message) || 'Error sending quote.', 'Quote Failed');
          })
          .finally(function(){
            button.disabled = false;
            button.textContent = original;
          });
      });
    });
  }

  function setupSendArtApprovalButtons(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-send-art-approval-button]').forEach(function(button){
      if (button.dataset.rumbleSendArtBound === '1') return;
      button.dataset.rumbleSendArtBound = '1';
      button.addEventListener('click', function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce || button.disabled) return;
        var original = button.textContent;
        button.disabled = true;
        button.textContent = 'Sending...';
        var body = new URLSearchParams();
        body.set('action', 'rumble_send_art_approval');
        body.set('nonce', rumbleData.nonce);
        body.set('order_id', button.getAttribute('data-rumble-order-id') || '');
        window.RumbleBusy.fetch(rumbleData.ajax, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body:body.toString()})
          .then(function(response){ return response.json().then(function(json){ if (!response.ok || !json.success) throw json; return json; }); })
          .then(function(json){
            showRumbleDialog((json.data && json.data.message) || 'Design approval sent.', 'Design Approval Sent');
          })
          .catch(function(error){ showRumbleDialog((error && error.data && error.data.message) || 'Error sending design approval.', 'Design Approval Failed'); })
          .finally(function(){ button.disabled = false; button.textContent = original; });
      });
    });
  }

  function setupReceivePayment(){
    var button = document.querySelector('[data-rumble-receive-payment]');
    var template = document.getElementById('rumble-receive-payment-template');
    if (!button || !template) return;
    button.addEventListener('click', function(){
      if (document.querySelector('.rumble-dialog-backdrop')) return;
      var backdrop = document.createElement('div');
      backdrop.className = 'rumble-dialog-backdrop';
      backdrop.appendChild(template.content.cloneNode(true));
      document.body.appendChild(backdrop);
      var form = backdrop.querySelector('form');
      var submitting = false, blocked = false, resultOpen = false;
      var save = form.querySelector('[type="submit"]');
      var cards = form.querySelector('[data-rumble-card-fields]');
      var expiryField = form.querySelector('[data-rumble-card-expiry]');
      expiryField.addEventListener('input', function(){
        var cursor = expiryField.selectionStart;
        var digitsBeforeCursor = expiryField.value.slice(0, cursor).replace(/\D/g, '').length;
        var digits = expiryField.value.replace(/\D/g, '').slice(0, 6);
        expiryField.value = digits.length > 2 ? digits.slice(0, 2) + ' / ' + digits.slice(2) : digits;
        var position = digitsBeforeCursor > 2 ? digitsBeforeCursor + 3 : digitsBeforeCursor;
        expiryField.setSelectionRange(position, position);
      });
      function close(){
        if (submitting || resultOpen) return;
        form.querySelectorAll('[data-rumble-card-number], [data-rumble-card-expiry], [data-rumble-card-cvv]').forEach(function(field){ field.value = ''; });
        backdrop.remove();
        document.removeEventListener('keydown', onKeydown);
        button.focus();
      }
      function resultDialog(title, message, success){
        resultOpen = true;
        backdrop.querySelector('.rumble-dialog').inert = true;
        var overlay = document.createElement('div');
        overlay.className = 'rumble-dialog-backdrop rumble-payment-result';
        overlay.innerHTML = '<section class="rumble-dialog" role="alertdialog" aria-modal="true" aria-labelledby="rumble-payment-result-title"><header><h2 id="rumble-payment-result-title"></h2></header><p></p><footer><button type="button">OK</button></footer></section>';
        overlay.querySelector('h2').textContent = title;
        overlay.querySelector('p').textContent = message;
        function dismiss(){
          overlay.remove();
          document.removeEventListener('keydown', resultKeys);
          resultOpen = false;
          backdrop.querySelector('.rumble-dialog').inert = false;
          if (success) window.location.reload();
          else form.elements.method.focus();
        }
        function resultKeys(event){
          if (event.key === 'Escape') event.preventDefault();
          if (event.key === 'Tab') { event.preventDefault(); overlay.querySelector('button').focus(); }
        }
        overlay.querySelector('button').addEventListener('click', dismiss);
        document.addEventListener('keydown', resultKeys);
        document.body.appendChild(overlay);
        overlay.querySelector('button').focus();
      }
      function onKeydown(event){
        if (resultOpen) return;
        if (event.key === 'Escape') event.preventDefault();
        if (event.key === 'Tab') {
          var fields = Array.prototype.filter.call(backdrop.querySelectorAll('input:not([type="hidden"]), select, textarea, button'), function(field){ return !field.disabled && field.offsetParent !== null; });
          var first = fields[0], last = fields[fields.length - 1];
          if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
      }
      function updateMethod(){
        var charge = form.elements.method.value === 'charge';
        cards.hidden = !charge;
        cards.disabled = !charge;
        save.textContent = charge ? 'Charge Card' : 'Save Payment';
        save.disabled = blocked && charge;
        form.elements.date.readOnly = charge;
        if (charge) form.elements.date.value = form.elements.date.max;
      }
      function postCard(data){
        data.set('action', 'rumble_invoice_card');
        return window.RumbleBusy.fetch(rumbleData.ajax, {method:'POST', credentials:'same-origin', body:data}).then(function(response){ return response.json(); });
      }
      function tokenize(){
        return new Promise(function(resolve, reject){
          if (!window.rumbleCard || !window.Accept) { reject({messages:[{code:'UNAVAILABLE', text:'Authorize.Net card entry is unavailable. Reload the invoice and try again.'}]}); return; }
          var expiry = form.querySelector('[data-rumble-card-expiry]').value.match(/^\s*(\d{1,2})\s*\/\s*(\d{2}|\d{4})\s*$/);
          if (!expiry) { reject({messages:[{code:'EXPIRY', text:'Enter the expiration date as MM / YY.'}]}); return; }
          var timeout = setTimeout(function(){ reject({messages:[{code:'TIMEOUT', text:'Card verification timed out. No charge was submitted.'}]}); }, 20000);
          Accept.dispatchData({authData:{apiLoginID:rumbleCard.login, clientKey:rumbleCard.client}, cardData:{
            cardNumber:form.querySelector('[data-rumble-card-number]').value.replace(/\s/g, ''),
            month:expiry[1].padStart(2, '0'), year:expiry[2].length === 2 ? '20' + expiry[2] : expiry[2],
            cardCode:form.querySelector('[data-rumble-card-cvv]').value,
            ...(form.elements.billing_zip.value.trim() ? {zip:form.elements.billing_zip.value.trim()} : {})
          }}, function(response){
            clearTimeout(timeout);
            if (response.messages.resultCode === 'Error') reject({messages:response.messages.message});
            else resolve(response.opaqueData);
          });
        });
      }
      backdrop.addEventListener('click', function(event){
        if (event.target.closest('[data-rumble-payment-cancel]')) close();
      });
      form.elements.method.addEventListener('change', updateMethod);
      form.addEventListener('submit', async function(event){
        if (submitting) { event.preventDefault(); return; }
        if (form.elements.method.value !== 'charge') { submitting = true; save.disabled = true; save.textContent = 'Saving…'; return; }
        event.preventDefault();
        if (blocked) return;
        submitting = true;
        save.disabled = true;
        save.textContent = 'Processing…';
        var finishPaymentLoading = window.RumbleBusy.begin(true);
        // FormData contains no card number, expiration, or CVV: those inputs have no names.
        var data = new FormData(form);
        form.elements.method.disabled = true;
        try {
          var token;
          try { token = await tokenize(); }
          catch (verification) {
            var messages = verification.messages || [{code:'UNAVAILABLE', text:'Card verification could not be completed.'}];
            data.set('verification_failed', '1');
            data.set('codes', messages.map(function(m){return m.code;}).join(','));
            var logged = await postCard(data);
            var detail = messages.map(function(m){return m.code + ': ' + m.text;}).join('\n');
            if (!logged.data || !logged.data.retry) detail += '\nThe private note could not be confirmed. Reload the invoice.';
            form.elements.request_id.value = crypto.randomUUID();
            resultDialog('Payment Failed', detail, false);
            return;
          }
          data.set('authnet_nonce', token.dataValue);
          data.set('authnet_data_descriptor', token.dataDescriptor);
          form.querySelector('[data-rumble-card-cvv]').value = '';
          var json = await postCard(data);
          if (json.success) {
            submitting = false;
            close();
            resultDialog('Payment Successful', 'Transaction ID: ' + json.data.transaction_id + '\n' + (json.data.receipt_sent ? 'Receipt emailed to the customer.' : 'Payment received. Receipt email could not be confirmed; check the private invoice notes.'), true);
          } else {
            blocked = !json.data || !json.data.retry;
            if (!blocked) form.elements.request_id.value = crypto.randomUUID();
            resultDialog('Payment Failed', (json.data && json.data.message) || 'Payment could not be confirmed. Check Authorize.Net before retrying.', false);
          }
        } catch (error) {
          blocked = true;
          resultDialog('Payment Not Confirmed', 'The response could not be received. Check the invoice and Authorize.Net before starting another charge.', false);
        } finally {
          finishPaymentLoading();
          submitting = false;
          form.elements.method.disabled = false;
          updateMethod();
        }
      });
      document.addEventListener('keydown', onKeydown);
      updateMethod();
      form.elements.amount.focus();
      form.elements.amount.select();
    });
    if (document.querySelector('[data-rumble-payment-error]')) button.click();
  }

  function setupSendInvoiceButtons(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-send-invoice]').forEach(function(button){
      if (button.dataset.rumbleSendInvoiceBound === '1') return;
      button.dataset.rumbleSendInvoiceBound = '1';
      button.addEventListener('click', function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce || button.disabled) return;
        var original = button.textContent;
        button.disabled = true;
        button.textContent = 'Sending...';
        var body = new URLSearchParams();
        body.set('action', 'rumble_send_invoice');
        body.set('nonce', rumbleData.nonce);
        body.set('invoice_id', button.getAttribute('data-rumble-invoice-id') || '');
        window.RumbleBusy.fetch(rumbleData.ajax, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body:body.toString()})
          .then(function(response){ return response.json().then(function(json){ if (!response.ok || !json.success) throw json; return json; }); })
          .then(function(json){ showRumbleDialog((json.data && json.data.message) || 'Invoice sent.', 'Invoice Sent'); })
          .catch(function(error){ showRumbleDialog((error && error.data && error.data.message) || 'Invoice could not be sent.', 'Invoice Failed'); })
          .finally(function(){ button.disabled = false; button.textContent = original; });
      });
    });
  }

  function setupDeleteInvoiceButtons(){
    document.querySelectorAll('[data-rumble-delete-invoice]').forEach(function(button){
      button.addEventListener('click', async function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce || button.disabled) return;
        button.disabled = true;
        var invoiceId = button.getAttribute('data-rumble-invoice-id') || '';
        try {
          var answer = await showRumbleConfirm('Delete invoice #' + invoiceId + '? This removes it from active invoices and invoice reporting. The order and payment history are kept.', 'Delete Invoice', 'Delete Invoice', 'Cancel');
          if (answer !== 'yes') return;
          var body = new URLSearchParams({action:'rumble_delete_invoice', nonce:rumbleData.nonce, invoice_id:invoiceId});
          var response = await window.RumbleBusy.fetch(rumbleData.ajax, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body:body.toString()});
          var json = await response.json();
          if (!response.ok || !json.success) throw json;
          window.location.href = json.data.redirect_url;
        } catch (error) {
          showRumbleDialog((error && error.data && error.data.message) || 'Invoice could not be deleted.', 'Delete Failed');
        } finally {
          button.disabled = false;
        }
      });
    });
  }

  function setupInvoiceNotes(){
    var invoiceButton = document.querySelector('[data-rumble-send-invoice]');
    if (!invoiceButton) return;
    document.querySelectorAll('.rumble-job-detail-screen .rumble-detail-card h3').forEach(function(heading){
      if (heading.textContent.trim() === 'Notes') heading.closest('.rumble-detail-card').hidden = true;
    });
  }

  function setupTimelineForm(form){
    form.addEventListener('submit', function(event){
      event.preventDefault();
    });
  }

  function setupUnsavedDetailGuard(statusForm){
    var timelineForm = detailTimelineFormFor(statusForm);
    if (!timelineForm || statusForm.dataset.rumbleUnsavedGuard === '1') return;
    statusForm.dataset.rumbleUnsavedGuard = '1';
    statusForm.dataset.rumbleSavedSnapshot = detailFieldSnapshot(statusForm);
    var navigating = false;

    function isActiveForm(){
      return document.documentElement.contains(statusForm);
    }

    function isDirty(){
      if (!isActiveForm()) return false;
      return detailFieldSnapshot(statusForm) !== (statusForm.dataset.rumbleSavedSnapshot || '');
    }

    function saveBeforeLeaving(url){
      if (!isActiveForm()) return;
      var button = statusUpdateButton(statusForm);
      saveStatusForm(statusForm, button, false).then(function(){
        navigating = true;
        window.location.href = url;
      }).catch(function(){});
    }

    function confirmLeave(url){
      showRumbleConfirm(
        'Changes were made on this page. Do you want to save before leaving?',
        'Unsaved Changes',
        'Yes, Save',
        'No, Leave'
      ).then(function(choice){
        if (choice === 'yes') {
          saveBeforeLeaving(url);
          return;
        }
        navigating = true;
        window.location.href = url;
      });
    }

    window.addEventListener('beforeunload', function(event){
      if (navigating || !isDirty()) return;
      event.preventDefault();
      event.returnValue = '';
    });

    document.addEventListener('click', function(event){
      if (navigating || !isDirty()) return;
      if (event.target.closest('.rumble-stage-count')) return;
      var target = event.target.closest('a[href], tr[data-url], [data-rumble-stage-url], [data-rumble-row-url], .rumble-job-card, .rumble-work-item, .rumble-calendar-item');
      if (!target) return;
      if (target.matches('a[href]') && (target.target === '_blank' || target.hasAttribute('download'))) return;
      var url = target.getAttribute('href') || target.getAttribute('data-url') || target.getAttribute('data-rumble-stage-url') || target.getAttribute('data-rumble-row-url') || target.href || '';
      if (!url || url.charAt(0) === '#') return;
      event.preventDefault();
      event.stopPropagation();
      confirmLeave(url);
    }, true);
  }

  function setupFreshBooksButtons(root){
    root = root || document;
    root.querySelectorAll('[data-rumble-freshbooks-invoice]').forEach(function(button){
      if (button.dataset.rumbleFreshbooksBound === '1') return;
      button.dataset.rumbleFreshbooksBound = '1';
      button.addEventListener('click', function(){
        if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) return;
        if (button.disabled) return;

        var original = button.textContent;
        var fbAction = button.getAttribute('data-rumble-freshbooks-action') || 'create';
        button.disabled = true;
        button.textContent = fbAction === 'update' ? 'Updating...' : 'Creating...';

        var body = new URLSearchParams();
        body.set('action', fbAction === 'update' ? 'rumble_update_freshbooks_invoice' : 'rumble_create_freshbooks_invoice');
        body.set('nonce', rumbleData.nonce);
        body.set('order_id', button.getAttribute('data-rumble-order-id') || '');

        window.RumbleBusy.fetch(rumbleData.ajax, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
          body: body.toString()
        })
          .then(function(response){
            return response.json().then(function(json){
              if (!response.ok || !json.success) throw json;
              return json;
            });
          })
          .then(function(json){
            showRumbleDialog(
              (json.data && json.data.message) || (fbAction === 'update' ? 'FreshBooks invoice updated.' : 'FreshBooks invoice created.'),
              fbAction === 'update' ? 'Invoice Updated' : 'Invoice Created'
            );
            if (fbAction === 'update') {
              button.disabled = false;
              button.textContent = original;
            } else {
              window.setTimeout(function(){ window.location.reload(); }, 700);
            }
          })
          .catch(function(error){
            button.disabled = false;
            button.textContent = original;
            showRumbleDialog(
              (error && error.data && error.data.message) || 'FreshBooks invoice failed.',
              'Invoice Failed',
              error && error.data && Array.isArray(error.data.details) ? error.data.details : []
            );
          });
      });
    });
  }

  function setupStageLinks(){
    document.querySelectorAll('[data-rumble-stage-url]').forEach(function(stage){
      if (stage.dataset.rumbleStageBound === '1') return;
      stage.dataset.rumbleStageBound = '1';
      stage.addEventListener('click', function(event){
        if (event.target.closest('.rumble-stage-count')) return;
        if (event.target.closest('a, button, input, select, textarea')) return;
        var url = stage.getAttribute('data-rumble-stage-url');
        if (url) {
          setRumbleBusyNow();
          window.location.href = url;
        }
      });
      stage.addEventListener('keydown', function(event){
        if (event.key !== 'Enter' && event.key !== ' ') return;
        if (event.target.closest('a, button, input, select, textarea')) return;
        var url = stage.getAttribute('data-rumble-stage-url');
        if (!url) return;
        event.preventDefault();
        setRumbleBusyNow();
        window.location.href = url;
      });
    });
  }

  function setupClickableRows(){
    document.querySelectorAll('[data-rumble-row-url]').forEach(function(row){
      if (row.dataset.rumbleClickableRowBound === '1') return;
      row.dataset.rumbleClickableRowBound = '1';
      row.addEventListener('click', function(event){
        if (event.target.closest('a, button, input, select, textarea')) return;
        if (row.dataset.rumbleRowUrl) {
          setRumbleBusyNow();
          window.location.href = row.dataset.rumbleRowUrl;
        }
      });
      row.addEventListener('keydown', function(event){
        if ((event.key === 'Enter' || event.key === ' ') && row.dataset.rumbleRowUrl) {
          event.preventDefault();
          setRumbleBusyNow();
          window.location.href = row.dataset.rumbleRowUrl;
        }
      });
    });
  }

  function setupOrderCards(){
    document.querySelectorAll('.rumble-job-card, .rumble-work-item, .rumble-calendar-item').forEach(function(card){
      if (card.dataset.rumbleOrderCardBound === '1') return;
      card.dataset.rumbleOrderCardBound = '1';
      card.addEventListener('click', function(event){
        if (card.dataset.rumbleWasDragged === '1') {
          event.preventDefault();
          card.dataset.rumbleWasDragged = '';
          return;
        }
        if (event.target.closest('a, button, input, select, textarea') && event.target.closest('a') !== card) return;
        if (card.href) {
          setRumbleBusyNow();
          window.location.href = card.href;
        }
      });
    });
  }

  function setupProductionCalendarDrag(){
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-rumble-production-item]'));
    var targets = Array.prototype.slice.call(document.querySelectorAll('[data-rumble-production-drop-date]'));
    if (!items.length || !targets.length) return;

    var dragged = null;

    function saveProductionDate(orderId, date){
      if (!window.rumbleData || !rumbleData.ajax || !rumbleData.nonce) {
        showRumbleDialog('Rumble saving is not available on this page.', 'Unable to Save');
        return Promise.reject(new Error('Missing Rumble AJAX settings.'));
      }

      var body = new URLSearchParams();
      body.set('action', 'rumble_update_production_date');
      body.set('nonce', rumbleData.nonce);
      body.set('order_id', orderId);
      body.set('production_date', date || '');

      return window.RumbleBusy.fetch(rumbleData.ajax, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body: body.toString()
      })
        .then(function(response){
          return response.json().then(function(json){
            if (!response.ok || !json.success) throw json;
            return json;
          });
        });
    }

    function clearDropState(){
      targets.forEach(function(target){ target.classList.remove('is-drop-target'); });
    }

    items.forEach(function(item){
      item.addEventListener('dragstart', function(event){
        var orderId = item.getAttribute('data-rumble-order-id') || '';
        if (!orderId) {
          event.preventDefault();
          return;
        }
        dragged = item;
        item.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', orderId);
      });

      item.addEventListener('dragend', function(){
        item.classList.remove('is-dragging');
        item.dataset.rumbleWasDragged = '1';
        window.setTimeout(function(){ item.dataset.rumbleWasDragged = ''; }, 0);
        dragged = null;
        clearDropState();
      });
    });

    targets.forEach(function(target){
      target.addEventListener('dragover', function(event){
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        clearDropState();
        target.classList.add('is-drop-target');
      });

      target.addEventListener('dragleave', function(event){
        if (!target.contains(event.relatedTarget)) target.classList.remove('is-drop-target');
      });

      target.addEventListener('drop', function(event){
        event.preventDefault();
        var orderId = event.dataTransfer.getData('text/plain') || (dragged && dragged.getAttribute('data-rumble-order-id')) || '';
        var date = target.getAttribute('data-rumble-production-drop-date') || '';
        clearDropState();
        if (!orderId) return;

        if (dragged) {
          target.appendChild(dragged);
          dragged.classList.remove('is-dragging');
        }

        saveProductionDate(orderId, date)
          .then(function(){
            window.location.reload();
          })
          .catch(function(error){
            showRumbleDialog((error && error.data && error.data.message) || 'Error updating production date.', 'Update Failed');
          });
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function(){
    setupStageScrollbars();
    document.querySelectorAll('[data-rumble-email-fields]').forEach(setupEmailFields);
    document.querySelectorAll('.rumble-order-form:not([data-rumble-customer-info])').forEach(setupNewOrderForm);
    document.querySelectorAll('[data-rumble-customer-info]').forEach(setupCustomerInfoForm);
    setupStickyItemHeaders();
    document.querySelectorAll('[data-rumble-search]').forEach(setupSearch);
    document.querySelectorAll('.rumble-note-form').forEach(setupNoteForm);
    document.querySelectorAll('.rumble-todo-form').forEach(setupTodoForm);
    document.querySelectorAll('.rumble-todo-complete-form').forEach(setupTodoCompleteForm);
    document.querySelectorAll('.rumble-status-form').forEach(setupStatusForm);
    document.querySelectorAll('.rumble-timeline-form').forEach(setupTimelineForm);
    document.querySelectorAll('.rumble-status-form').forEach(setupUnsavedDetailGuard);
    setupEditOrderLinks();
    setupSendArtApprovalButtons();
    setupSendQuoteButtons();
    setupSendInvoiceButtons();
    setupDeleteInvoiceButtons();
    setupReceivePayment();
    setupInvoiceNotes();
    setupCustomerTextButtons();
    setupFreshBooksButtons();
    setupConsolidateSizesButtons();
    setupStageLinks();
    setupClickableRows();
    setupOrderCards();
    setupProductionCalendarDrag();
  });
})();

// Open the customer row returned to after saving package progress.
(function(){
  function openPopupCustomer(){
    if(!/^#customer-\d+$/.test(window.location.hash))return;
    const row=document.getElementById(window.location.hash.slice(1));
    if(row && row.matches('details.rumble-popup-customer'))row.open=true;
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',openPopupCustomer);
  else openPopupCustomer();
  window.addEventListener('hashchange',openPopupCustomer);
})();

// Queue line visibility and scaling are local to each report graph.
(function(){
  'use strict';
  function setupQueueCharts(){
    document.querySelectorAll('[data-rumble-queue-chart]').forEach(function(panel){
      var toggles = panel.querySelectorAll('[data-rumble-queue-toggle]');
      function redraw(){
        var max = -Infinity;
        var min = Infinity;
        toggles.forEach(function(toggle){
          var group = panel.querySelector('[data-queue-series="' + toggle.dataset.rumbleQueueToggle + '"]');
          if (!group) return;
          group.style.display = toggle.checked ? '' : 'none';
          group.querySelectorAll('[data-queue-value]').forEach(function(point){
            // Explicit tabindex must be removed from hidden SVG points too.
            point.setAttribute('tabindex', toggle.checked ? '0' : '-1');
            if (toggle.checked) {
              var value = Number(point.dataset.queueValue);
              min = Math.min(min, value);
              max = Math.max(max, value);
            }
          });
        });
        // Fit the visible data with a small margin, rather than forcing zero
        // or a one-day minimum that flattens smaller queues.
        if (!Number.isFinite(min)) { min = 0; max = 1; }
        else {
          var padding = (max - min || max || 1) * 0.05;
          min = Math.max(0, min - padding);
          max += padding;
        }
        var span = max - min;
        var decimals = Math.max(2, Math.min(8, -Math.floor(Math.log10(span / 4)) + 1));
        panel.querySelectorAll('[data-queue-tick]').forEach(function(tick){
          tick.textContent = String(Number((min + span * Number(tick.dataset.queueTick) / 4).toFixed(decimals)));
        });
        panel.querySelectorAll('[data-queue-value]').forEach(function(point){
          point.setAttribute('cy', 205 - (Number(point.dataset.queueValue) - min) / span * 168);
        });
        panel.querySelectorAll('[data-queue-from]').forEach(function(line){
          line.setAttribute('y1', 205 - (Number(line.dataset.queueFrom) - min) / span * 168);
          line.setAttribute('y2', 205 - (Number(line.dataset.queueTo) - min) / span * 168);
        });
      }
      toggles.forEach(function(toggle){ toggle.addEventListener('change', redraw); });
      redraw();
      window.addEventListener('pageshow', redraw);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setupQueueCharts);
  else setupQueueCharts();

  document.addEventListener('click', function(event){
    var trigger = event.target.closest('[data-rumble-shipping-label]');
    if (!trigger) return;
    var backdrop = document.createElement('div');
    backdrop.className = 'rumble-dialog-backdrop';
    backdrop.innerHTML = '<section class="rumble-dialog rumble-shipping-dialog" role="dialog" aria-modal="true" aria-labelledby="rumble-shipping-title" tabindex="-1">' +
      '<header><h2 id="rumble-shipping-title">Print Shipping Label</h2></header><div class="rumble-shipping-dialog-body">' +
      '<div class="rumble-shipping-fields"></div><p class="rumble-shipping-message" role="alert"></p><div class="rumble-shipping-rates" hidden><label>Shipping preference<select data-shipping-preference><option value="cheapest">Cheapest</option><option value="fastest">Fastest</option></select></label><label>Shipping service<select data-shipping-rate></select></label><small data-shipping-mode></small></div></div>' +
      '<footer><button type="button" data-rumble-dialog-secondary data-shipping-close>Close</button><button type="button" data-shipping-rates>Get Rates</button><button type="button" data-shipping-buy hidden>Buy &amp; Open PDF</button></footer></section>';
    var fields = backdrop.querySelector('.rumble-shipping-fields');
    function addShippingGroup(title, groupClass, definitions, helpText) {
      var group = document.createElement('fieldset'); group.className = 'rumble-shipping-group ' + groupClass;
      var legend = document.createElement('legend'); legend.textContent = title; group.appendChild(legend);
      var row = document.createElement('div'); row.className = 'rumble-shipping-field-row';
      definitions.forEach(function(def){
        var label = document.createElement('label');
        var caption = document.createElement('span'); caption.textContent = def[1]; label.appendChild(caption);
        var control = document.createElement('span'); control.className = 'rumble-shipping-input';
        var input = document.createElement('input'); input.name = def[0]; input.type = 'number'; input.value = def[2];
        input.min = def[3]; input.step = def[4];
        if (def[5]) input.max = def[5];
        control.appendChild(input);
        var unit = document.createElement('span'); unit.textContent = def[6]; control.appendChild(unit);
        label.appendChild(control); row.appendChild(label);
      });
      group.appendChild(row);
      if (helpText) {
        var help = document.createElement('small'); help.className = 'rumble-shipping-help'; help.textContent = helpText; group.appendChild(help);
      }
      fields.appendChild(group);
    }
    function addManualField(name, label, type, required) {
      var labelEl = document.createElement('label');
      var caption = document.createElement('span'); caption.textContent = label; labelEl.appendChild(caption);
      var input = document.createElement('input'); input.name = name; input.type = type || 'text'; input.required = !!required;
      labelEl.appendChild(input); return labelEl;
    }
    if (trigger.dataset.manual === '1') {
      var address = document.createElement('fieldset'); address.className = 'rumble-shipping-group is-address';
      var legend = document.createElement('legend'); legend.textContent = 'Ship to'; address.appendChild(legend);
      var row = document.createElement('div'); row.className = 'rumble-shipping-field-row is-address';
      [['to[name]','Name',true],['to[company]','Company',false],['to[street1]','Street address',true],['to[street2]','Apartment / suite',false],['to[city]','City',true],['to[state]','State',true],['to[zip]','ZIP code',true],['to[phone]','Phone',false],['to[email]','Email',false],['reference','Reference / description',false]].forEach(function(def){ row.appendChild(addManualField(def[0],def[1],def[0]==='to[email]'?'email':'text',def[2])); });
      address.appendChild(row); var help = document.createElement('small'); help.className = 'rumble-shipping-help'; help.textContent = 'US destinations only. Use this for vendor returns or shipments without a customer order.'; address.appendChild(help); fields.appendChild(address);
    }
    if (trigger.dataset.orderId) {
      backdrop.style.visibility = 'hidden';
      var packageGroup = document.createElement('fieldset'); packageGroup.className = 'rumble-shipping-group is-package-items';
      var packageLegend = document.createElement('legend'); packageLegend.textContent = 'Items in this package'; packageGroup.appendChild(packageLegend);
      var packageRows = document.createElement('div'); packageRows.className = 'rumble-shipping-package-rows'; packageGroup.appendChild(packageRows);
      var packageHelp = document.createElement('small'); packageHelp.className = 'rumble-shipping-help'; packageHelp.textContent = 'Enter what is going in this package. Remaining quantities stay available for later labels.'; packageGroup.appendChild(packageHelp);
      fields.appendChild(packageGroup);
      var packageBody = new URLSearchParams({action:'rumble_shipping_package_items',nonce:rumbleData.nonce,order_id:trigger.dataset.orderId});
      window.RumbleBusy.fetch(rumbleData.ajax,{method:'POST',credentials:'same-origin',body:packageBody}).then(function(response){ return response.json(); }).then(function(json){
        if (!json.success) throw new Error((json.data && json.data.message) || 'The order items could not be loaded.');
        var table = document.createElement('div'); table.className = 'rumble-detail-items rumble-detail-items-grid rumble-shipping-package-items';
        var headRow = document.createElement('div'); headRow.className = 'rumble-detail-items-row rumble-detail-items-head';
        ['Description', 'Color', 'XS', 'S', 'M', 'L', 'XL', 'Other'].forEach(function(label){ var span = document.createElement('span'); span.textContent = label; headRow.appendChild(span); });
        table.appendChild(headRow);
        (json.data.items || []).forEach(function(item){
          var availableSizes = item.sizes || {};
          if (!Object.keys(availableSizes).some(function(size){ return Number(availableSizes[size].remaining) > 0; })) return;
          var row = document.createElement('div'); row.className = 'rumble-detail-items-row';
          [item.name, item.color || '-'].forEach(function(value){ var cell = document.createElement('span'); cell.textContent = value; row.appendChild(cell); });
          ['XS', 'S', 'M', 'L', 'XL', 'Other'].forEach(function(size){
            var cell = document.createElement('span');
            var sizeKey = size === 'Other' ? 'OTHER' : size;
            var sizeData = availableSizes[sizeKey];
            if (sizeData && Number(sizeData.remaining) > 0) {
              var input = document.createElement('input'); input.type = 'number'; input.name = 'package_items[' + item.item_id + '][' + sizeKey + ']'; input.min = '0'; input.max = String(sizeData.remaining); input.step = '1'; input.value = String(sizeData.remaining); input.setAttribute('aria-label', size + ' quantity, remaining ' + sizeData.remaining); cell.appendChild(input);
            }
            row.appendChild(cell);
          });
          table.appendChild(row);
        });
        packageRows.appendChild(table);
        if (!packageRows.children.length) packageRows.textContent = 'All order items have already been assigned to active shipping labels.';
        backdrop.style.visibility = '';
      }).catch(function(error){ packageRows.textContent = error.message; backdrop.style.visibility = ''; });
    }
    addShippingGroup('Package dimensions', 'is-dimensions', [
      ['parcel[length]','Length','','0.01','0.01','','in'],
      ['parcel[width]','Width','','0.01','0.01','','in'],
      ['parcel[height]','Height','','0.01','0.01','','in']
    ], 'Leave all three blank when using a shipping bag.');
    addShippingGroup('Packed weight', 'is-weight', [
      ['parcel[pounds]','Pounds','0','0','1','','lb'],
      ['parcel[ounces]','Ounces','0','0','0.01','15.99','oz']
    ], 'Enter the total packed weight, including the box or bag.');
    document.body.appendChild(backdrop);
    var dialog = backdrop.querySelector('.rumble-shipping-dialog');
    var message = backdrop.querySelector('.rumble-shipping-message');
    var rateWrap = backdrop.querySelector('.rumble-shipping-rates');
    var preferenceSelect = backdrop.querySelector('[data-shipping-preference]');
    var rateSelect = backdrop.querySelector('[data-shipping-rate]');
    var ratesButton = backdrop.querySelector('[data-shipping-rates]');
    var buyButton = backdrop.querySelector('[data-shipping-buy]');
    var shipmentId = 0;
    var availableRates = [];
    function applyShippingPreference() {
      if (!availableRates.length) return;
      var selected = availableRates[0];
      if (preferenceSelect.value === 'fastest') {
        availableRates.forEach(function(rate){
          var days = Number(rate.delivery_days);
          var selectedDays = Number(selected.delivery_days);
          if (rate.delivery_days !== null && rate.delivery_days !== '' && Number.isFinite(days) &&
              (selected.delivery_days === null || selected.delivery_days === '' || !Number.isFinite(selectedDays) || days < selectedDays)) selected = rate;
        });
      }
      rateSelect.value = selected.id;
    }
    preferenceSelect.addEventListener('change', applyShippingPreference);
    backdrop.querySelector('[data-shipping-close]').addEventListener('click', function(){ backdrop.remove(); trigger.focus(); });
    ratesButton.addEventListener('click', function(){
      var invalid = backdrop.querySelector('input:invalid'); if (invalid) { invalid.reportValidity(); return; }
      var body = new URLSearchParams({action:'rumble_shipping_modal_rates',nonce:rumbleData.nonce,order_id:trigger.dataset.orderId || '0'});
      backdrop.querySelectorAll('input').forEach(function(input){ body.set(input.name,input.value); });
      message.textContent = ''; ratesButton.disabled = true;
      window.RumbleBusy.fetch(rumbleData.ajax,{method:'POST',credentials:'same-origin',body:body}).then(function(response){ return response.json(); }).then(function(json){
        if (!json.success) throw new Error((json.data && json.data.message) || 'Rates could not be loaded.');
        shipmentId = json.data.shipment_id; rateSelect.textContent = ''; availableRates = json.data.rates;
        availableRates.forEach(function(rate){ var option=document.createElement('option'); option.value=rate.id; option.textContent=(rate.carrier_label || rate.carrier)+' / '+rate.service+' — $'+Number(rate.rate).toFixed(2)+(rate.delivery_days !== null && rate.delivery_days !== '' ? ' — '+rate.delivery_days+' business days' : ''); rateSelect.appendChild(option); });
        applyShippingPreference();
        backdrop.querySelector('[data-shipping-mode]').textContent = json.data.mode === 'test' ? 'Test mode: no carrier charge.' : 'Production mode: buying creates real postage.';
        rateWrap.hidden=false; buyButton.hidden=false;
      }).catch(function(error){ message.textContent=error.message; }).finally(function(){ ratesButton.disabled=false; });
    });
    buyButton.addEventListener('click', function(){
      if (!shipmentId) return;
      var labelWindow = window.open('', '_blank');
      var body = new URLSearchParams({action:'rumble_shipping_modal_buy',nonce:rumbleData.nonce,shipment_id:String(shipmentId),rate_id:rateSelect.value});
      message.textContent=''; buyButton.disabled=true;
      window.RumbleBusy.fetch(rumbleData.ajax,{method:'POST',credentials:'same-origin',body:body}).then(function(response){ return response.json(); }).then(function(json){
        if (!json.success) throw new Error((json.data && json.data.message) || 'The label could not be created.');
        if (labelWindow) labelWindow.location = json.data.label_url; else window.open(json.data.label_url,'_blank');
        backdrop.remove(); trigger.focus();
      }).catch(function(error){ if (labelWindow) labelWindow.close(); message.textContent=error.message; }).finally(function(){ buyButton.disabled=false; });
    });
    dialog.focus();
  });
})();
