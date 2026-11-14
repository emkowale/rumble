# Ravage mockups (Rumble first)

Ravage is optional and **off by default**. Enable it in WordPress → Rumble → Integrations → Rumble Administration → Ravage mockups, then save settings. The editor is available only to WordPress administrators who already have Rumble access.

## Use

1. Open Edit Order (or New Order), then the item's existing **Art** button.
2. Choose **Create Mockup**. Browse the `~Resources` garment folders; filter by garment filename/style/color. **Refresh Drive folder** rereads that folder.
3. Select a blank PNG/JPG/WebP. Add names, numbers, and logo images from your device or a Drive file link within TBT Customer Art. Multiple logo/name/number layers are supported (up to 20).
4. Drag each box to position it; drag its lower-right corner to resize. Arrow keys move a focused box; Shift+arrows resize it. Select a text layer to change text, font, and ink color.
5. **Use Mockup** saves an immutable PNG proof and editable project, then appends the proof link to the existing Art dialog. Save that dialog and the order normally. It never saves the order automatically.
6. Reopen Art and choose **Edit Mockup** to reopen a saved project. Each saved revision adds a new proof; older proof and original artwork links are preserved. Use the existing Art text field to remove an old proof link when desired.

Cancelling the editor discards unsaved placement changes. Cancelling the Art dialog leaves the order's links untouched; a proof already created by Use Mockup remains stored but unattached. No emails, approvals, payments, order statuses, or production records are changed by Ravage itself.

## Templates and storage

Master folder: https://drive.google.com/drive/folders/11H5_au9fKrnZIUKYm_BNCCUbOcGL_M7R

The picker preserves the existing folder structure. Browser-compatible PNG/JPG/WebP files are supported. Photoshop and TIFF files must first be exported as PNG. Device uploads respect the site's upload limit. Drive images are limited to 20 MB and 25 megapixels; working copies are capped at 2000 px on the longest edge. These are visual proofs, not dimensioned production artwork. Original art remains separate.

Rumble's existing Drive token provider is used when configured, with the existing active Soundwave Hub service-account connection as fallback. Ravage makes only read requests to Drive. No new credentials are stored or sent to the browser. Google reference: [files.list](https://developers.google.com/workspace/drive/api/reference/rest/v3/files/list) and [files.get](https://developers.google.com/workspace/drive/api/reference/rest/v3/files/get).

Selected images are cached by content hash under `uploads/rumble-ravage/`. A project stores references to these snapshots, the source file IDs/version timestamps, and normalized layer positions. Existing proofs do not change when a Drive original changes. Projects are private `rumble_ravage` posts; PNG proofs remain regular image links so the existing Art workflow can use them with the feature off.

## Disable / rollback

Uncheck **Ravage mockups** and save settings. New requests are rejected and editor assets/buttons disappear on reload; original Art controls and saved PNG links remain usable. No database restoration is needed.

Code integration changes are one require in `rumble.php`, a custom event in `assets/front.js`, and the optional settings checkbox/default/sanitizer in `includes/settings.php`. Other files are new Ravage-specific files. Do not restore the full plugin or database from an old snapshot over subsequent work. A file-level backup and change manifest are kept in `/home/eric/dev/rumble-ravage-20260925`.

## Validation

- `php tests/ravage.php`: server permission, disabled state, nonce, asset references, placement bounds, style allowlist, malformed image/project validation.
- Existing order-clock, quote-acceptance, payment-confirmation, and payment-error regression suites.
- Isolated browser harness with the actual Art dialog, placement engine and shared loader: drag/resize, explicit Art Save, cancellation, reopen, failure, row duplication, overlapping requests, Back restoration, and editor absent.
- Temporary WordPress/WooCommerce installation with a separate empty test database and mail blocked: real Drive browsing/download, upload, image processing, PNG/project persistence, replay of a save request, reopening, no implicit order save, explicit normal order save/reload, and disabling the editor while saved proof images stay available.

Sunstreaker and Bumblebee are not modified. The extracted normalized placement core in `assets/ravage/engine.js` is independent of WordPress and intended for later Bumblebee integration. This release does not migrate Sunstreaker product boundary data.
