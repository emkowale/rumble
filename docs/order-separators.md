# Order separators

In **Edit Order**, click the blue **+** above a line's green **+** to insert a
separator immediately below that line. Enter the section description and use the
existing drag handle to reposition it. The existing X removes it. Use the normal
Save button; the existing Working overlay handles saving.

The green **+** continues to duplicate products. There is no conversion action
and no separate Separator toolbar button. Product cell borders stretch to the
same row height so the item table stays aligned.

Separators display as full-width headings in order details, customer quotes and
quote email, Rumble invoices, work orders, and packing slips. They have no sizes,
vendor, purchasing requirement, price, tax, or pieces. FreshBooks exports omit
these non-billable headings. Combined production batches omit source headings
when grouping garments; individual order paperwork retains their positions.

Order 44696's existing lines remain unchanged. Existing purchasing-cart contents
are not rewritten retroactively.

## Storage and compatibility

The payload uses `row_type: separator`; the corresponding WooCommerce line item
uses `_rumble_row_type: separator`, zero quantity, and zero total. Keeping one
line per heading preserves the existing payload/item alignment. The server
whitelists description-only payload fields and discards stale or forged product
fields. Order reconstruction retains the explicit type. No schema migration,
order status change, or source-order relationship change is required.

Implementation touches `rumble.php`, `includes/order-separators.php`, the front
editor (`includes/front.php`, `assets/front.js`, `assets/front.css`), save and
consolidation (`includes/ajax.php`), purchasing
(`includes/purchasing/class-eject-service.php`), reconstruction
(`includes/woocommerce_bridge.php`), and paperwork/quote exports
(`includes/workorders.php`, `includes/invoices.php`, `includes/accept.php`,
`includes/email.php`, `includes/freshbooks.php`). Existing unrelated edits are
preserved.

## Verification

- `php tests/order-separators.php`: standalone save normalization, zero product
  values, type preservation on reopening, purchasing exclusions, counts, and PDF
  heading regression checks; no database or mail.
- `tests/order-separators-browser.cjs`: authenticated editor checks using a
  temporary cookie file via `RUMBLE_TEST_AUTH` and Playwright via
  `PLAYWRIGHT_MODULE`. Exercises blue + placement and size, insertion position, aligned cell borders,
  add/delete, drag after editing a heading, counts, and mobile controls. Blocks order save requests.
- Existing quote acceptance, vendor ordering, email recipient, invoice reporting,
  popup action note, and order clock tests passed.
- PHP syntax checks and JavaScript syntax checks passed.

Live browser checks used order 44696 without saving its changes. The desktop
screenshot was inspected and mobile controls were checked in the browser. The drag code defers dynamic row cleanup
while a placeholder is active: moving a focused textarea can otherwise fire a
change event in the middle of the DOM move and remove its placeholder.
