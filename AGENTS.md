# Rumble / Soundwave Project Rules

Rumble is the production/order-management system on the hub WordPress site.
Soundwave runs on affiliate/pop-up WordPress sites and sends orders to Rumble.

## Popup Store Closing
When a popup store reaches its closing date:
1. Gather ALL qualifying orders for that store/close cycle.
2. Send them to Rumble as ONE combined production order.
3. Preserve every original affiliate WooCommerce order ID.
4. Never transfer an order twice.
5. Store closing dates must be handled reliably.
6. Once Rumble confirms that every qualifying source order and quantity is included in the combined order, Soundwave must mark those source customer orders Completed immediately. Do not wait for production completion. Source Completed means the transfer to Rumble is complete; Rumble continues tracking production separately.
7. Orders already linked to a confirmed combined order must not be sent again by completion or manual-sync hooks.

## Status Synchronization

Rumble is authoritative for production status.
Affiliate source orders are marked Completed when transfer into the confirmed combined Rumble production order succeeds. They do NOT wait for production completion.
When the combined Rumble production order later changes production status or is completed, Rumble may notify Soundwave for synchronization, logging, reporting, or other downstream actions, but this must not cause the original source orders to be transferred again or create duplicate combined orders.
Use authenticated communication with logging and retry support.

## Production Paperwork
Each closed popup store should normally create:
- ONE combined production work order
- ONE packing slip for EACH original customer order

Do not create separate production work orders for every customer order.

## Design Handling
Design identity is independent of garment identity.

The same actual logo/artwork used on multiple garments is ONE design.

Do not duplicate designs because of:
- garment
- SKU
- color
- size
- variation

The design section/column must show ONE image for each actual unique design.
A store may have many garments but usually only 2-3 actual designs.

## PDF Layout -- CRITICAL
Production staff depend on a consistent layout.

DO NOT redesign, rearrange, modernize, or move existing PDF fields without explicit instruction.

The TOP RIGHT must always show:
WORK ORDER NUMBER

Do not replace or clutter this area with:
- popup store number
- affiliate ID
- store ID
- batch ID
- internal metadata

Keep internal tracking data in WordPress/order metadata whenever possible.

Changes to PDFs should focus on:
- eliminating duplicate artwork
- reducing pages
- reducing paper usage
- preserving the existing familiar layout

## Packing Slips
Create one packing slip per originating customer order containing:
- original order number
- customer
- products
- colors
- sizes
- quantities
- shipping/delivery/pickup information

Do not repeat unnecessary large artwork images on packing slips.

## Development Rules
Before changing Rumble or Soundwave:
1. Inspect the current implementation.
2. Trace existing order metadata and relationships.
3. Extend existing architecture instead of inventing replacement systems.
4. Preserve compatibility with existing orders where practical.
5. Never move production PDF fields without explicit approval.
6. When given an order number, inspect the ACTUAL WooCommerce order, database metadata, logs and related Soundwave/Rumble records instead of guessing.
7. Preserve the relationship between every combined Rumble order and all originating affiliate orders.

## Codex Efficiency Rules

To reduce unnecessary repository scanning and token/usage consumption:

1. Start with the smallest relevant scope.
2. Do not scan the entire repository unless the task requires it.
3. Read only files directly related to the requested behavior.
4. Reuse existing classes, functions, hooks, metadata, and APIs whenever possible.
5. Do not refactor unrelated code.
6. Do not rename existing hooks, functions, classes, metadata keys, option names, or database fields unless explicitly requested.
7. Do not create replacement architecture when the current architecture can be extended safely.
8. Do not repeatedly re-read unchanged files.
9. Ignore unrelated warnings/errors unless they directly block the requested task.
10. Make the smallest viable change first, then verify it.

## Change Safety

Before editing:
1. Identify the exact files involved.
2. Trace the existing execution path.
3. Inspect relevant metadata and relationships.
4. State briefly what will be changed.
5. Then implement.

Never:
- discard unrelated user changes
- reset or overwrite uncommitted work
- force-push
- rewrite Git history
- modify WordPress core
- modify unrelated plugins/themes
- modify server configuration unless explicitly instructed

## WordPress / WooCommerce Safety

- Sanitize input.
- Escape output.
- Use nonces for state-changing admin actions.
- Check capabilities where appropriate.
- Prefer WordPress/WooCommerce APIs over direct database manipulation where practical.
- Preserve HPOS compatibility.
- Preserve existing order/product metadata.
- Do not change order status unless required by the defined Rumble/Soundwave workflow.
- Never mark an order paid unless explicitly required.

## Debugging

When debugging:
1. Reproduce or trace the failure.
2. Identify the root cause.
3. Fix the root cause rather than masking symptoms.
4. Avoid speculative edits.
5. Do not change multiple unrelated systems at once.

When an order number is provided, inspect that specific order and its actual:
- WooCommerce metadata
- source-order relationships
- combined-order relationships
- Soundwave metadata
- Rumble metadata
- relevant logs

Do not infer what happened from code alone when live order data is available.

## Testing

After changes:
- Run PHP syntax checks on every modified PHP file.
- Run existing automated tests if available.
- Check JavaScript syntax if JS was modified.
- Verify the exact workflow requested.
- Verify no duplicate transfer/order creation was introduced.
- Verify existing order relationships remain intact.

Do not say something was tested unless it was actually tested.

## Final Response

Keep Codex's final response short.

Include:
- what changed
- files changed
- what was tested
- any remaining issue or manual action

Do not provide a long explanation unless asked.

## Live Plugin Release Workflow

When a plug-in is live-edited to solve a production problem, treat that live working tree as the source of truth.

1. Work from the live plug-in directory in the brain dump.
2. Inspect the current working tree and preserve all intentional edits.
3. Run that plug-in's `release.sh patch` from its repository root.
4. The release script must initialize Git and configure the GitHub `origin` if missing, fetch the remote branch/tags, bump the plug-in version, stage all source changes except generated `artifacts/` and `package/` directories, commit, tag, push `main` and the version tag, and build the ZIP.
5. Never stage only the version file and changelog when the repository already has a `HEAD`; live source edits must be included.
6. GitHub Release publication is optional after the branch/tag push and requires authenticated `gh` access with release-write permission.

## Loading Feedback — Required for Every Feature

Always use Rumble's shared search-style **Working** modal for new or modified loading and saving operations. Do not introduce a separate spinner/modal system.

- Enqueue `rumble-busy` via `rumble_enqueue_busy_assets()` and declare it as a script dependency. Standalone customer pages use `rumble_print_busy_assets()`.
- Use `window.RumbleBusy.fetch(...)` for fetch requests. It tracks the response body and clears on success, failure, or abort.
- For jQuery AJAX or multi-step asynchronous work, call `var finish = window.RumbleBusy.begin(true)` and call `finish` in `.always(...)` or `finally`. Keep the modal active for the full operation, including third-party callbacks.
- Same-tab native form submissions and normal navigation receive the shared loader automatically. Preserve validation, cancellation, submitter names/values, and existing unsaved-change checks.
- Prevent duplicate saves/submissions. Overlapping operations must not clear each other's loader.
- Downloads and new-tab links/forms must not leave the originating page blocked; do not fake completion with a timer.
- Verify success, failure, cancellation, overlapping requests, and browser Back restoration when changing loading behavior.

## CLI and Live Database Verification

- `/mnt/vicki.biz` is an SSHFS mount of `root@vicki.biz:/`. WordPress's `DB_HOST=localhost` refers to that server, not the local workstation.
- Local `php` resolves to `/home/eric/.local/bin/php`, which loads the user-installed PHP 8.3 `mysqlnd`, `mysqli`, and `pdo_mysql` extensions. Installation details are in `/home/eric/.local/lib/php-mysql/README.md`.
- For live checks, use existing SSH access: `ssh -o BatchMode=yes root@vicki.biz`, then run PHP in `/home/thebeartraxs/public_html`. Server PHP already has MySQL support.
- For read-only database inspection, define `SHORTINIT` before requiring `wp-load.php` and use `$wpdb`. Avoid a full bootstrap merely to inspect data, since plugin initialization may write data or trigger jobs.
- Do not print database credentials or send real customer mail to verify environment access.
- On 2026-09-23, a server-side WordPress `SELECT 1` succeeded. Do not assume MySQL support is missing without checking the current environment.

## Shipping Printer Experiment (Paused 2026-09-24)

- Do not change Rumble's live shipping workflow or disable ShipStation until a separate print path has been proven.
- The preferred direction is a Linux print server (temporary test on Eric's Linux laptop, then likely a Raspberry Pi) using CUPS and the official Labelife Linux driver. The PM-2410-BT printer should remain available to users on phones, Macs, Windows, and Linux through Rumble; end-user devices should not need printer drivers.
- The Windows host `DESKTOP-S7U72E0` is at `192.168.1.216` and shares a printer named `4x6 Label Printer`. The share is visible anonymously, but remote SMB print submission returned `NT_STATUS_ACCESS_DENIED`; local Windows test-page printing works. Do not spend more time weakening Windows printer security unless explicitly requested.
- The printer model is Labelife `PM-2410-BT`; Bluetooth advertisement seen from the laptop was `PM2410BT-E73C`, MAC `B8:A1:BA:A9:E7:3C`. The laptop has Bluetooth and CUPS active, and the matching `PM-2410-BT` CUPS PPD/filter is installed. Labelife's official Linux driver archive was downloaded to `/tmp/labelife-driver` and contains `LabelPrinter-2.5.0.002`, `x86_64/rastertolabeltspl`, `x86_64/labelInstall`, and `ppds/PM-2410-BT.ppd`.
- A marked 4x6 test label was generated at `/tmp/rumble-printer-test/test.pdf` and converted to printer raster at `/tmp/rumble-printer-test/test.prn`. It was never printed successfully. SMB and direct Windows spooler tests failed; no Rumble code or ShipStation data changed.
- Labelife documentation says the printer must be powered on and added through the computer driver's Bluetooth workflow; it does not document a Linux Bluetooth PIN. The laptop's Bluetooth desktop agent initially interfered; an interactive `bluetoothctl` agent was later established, but the printer stopped advertising after pairing attempts. The last known laptop scan saw only other nearby devices.
- To resume: turn Bluetooth off on the Windows host and nearby phones, power-cycle the printer, leave only the Linux laptop Bluetooth enabled, run an interactive `bluetoothctl` scan, pair `B8:A1:BA:A9:E7:3C` if it reappears (try PIN `0000` only if prompted), create a CUPS queue with `/usr/share/cups/model/label/PM-2410-BT.ppd`, and print the marked test label. Use USB if Bluetooth remains unreliable. Do not begin the Rumble connector until this local CUPS print succeeds.
- Official references: Labelife Linux driver (`https://help.labelife.net/portal/en/kb/articles/how-to-install-printer-drivers-in-linux`) and Bluetooth setup (`https://help.labelife.net/portal/en/kb/articles/poshmark-how-to-use-pm241-bt-printer-to-print-4-6-shipping-labels-21-2-2025`).

## Modal Dialog Behavior

- All Rumble popup modal dialogs and message boxes require an explicit action on a control inside the dialog to dismiss (for example OK, Cancel, Close, or an action button/link).
- Clicking the background/backdrop or pressing Escape must not dismiss a modal. Do not add global Enter-to-dismiss handlers; normal keyboard activation of a focused dialog control remains supported.
- Apply this convention to existing and future Rumble dialogs, including purchasing, artwork, and payment messages. Shared Working loading overlays still finish when their tracked operation completes.


## Interface Consistency

- Every new or modified Rumble button must reuse the existing Rumble button styles, including colors, sizing, typography, borders, hover, focus, and disabled states. Extend the shared CSS selectors instead of introducing a separate visual style or leaving browser-default buttons.
- Keep new controls consistent with comparable existing Rumble controls. This is a standing user preference for all future interface work.
- All Rumble form controls, including date inputs and dropdowns, must match comparable textboxes: rounded corners, borders, backgrounds, heights, padding, typography, and focus styles. Native date inputs must not appear as square browser-default fields.
- Filter bars must align their inputs, dropdowns, and action buttons horizontally with matching heights and aligned labels. Apply and Reset must share the same button styling, font size, weight, hover, and focus states. On narrow screens, wrap in an orderly layout while keeping each row aligned.
- Reuse shared control and button styles. Verify computed styles and alignment in a browser, accounting for WordPress/theme CSS and native date controls; a CSS-only fixture does not establish that the live page looks correct. Do not claim live visual verification when authentication prevents it.
