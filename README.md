# FileReducer – Image Optimizer (WordPress plugin)

Developer notes. The WordPress.org description, external-services disclosure and changelog live in `readme.txt`.

## How it works
- **Connect**: approve on filereducer.com (one-time code exchange), paste an API key, `define( 'FILEREDUCER_API_KEY', '…' )`, or `wp filereducer connect <key>`. The key is stored encrypted (OpenSSL AES-256-GCM or Sodium). Nothing is sent to FileReducer before the site is connected.
- **Optimize**: the full-size image is sent to the API (charged by file size). The compressed file is written to `uploads/FileReducer/YYYY/MM/`; the original upload is never overwritten. Thumbnails are rebuilt locally from the compressed file.
- **Use compressed URLs** (default on): the attachment and post content point at the compressed copy. Turning it off points them back at the original, in batches (REST + WP-Cron).
- **WebP** (default off): `photo.jpg.webp` is made on this server next to the compressed file (no credit) and served with `<picture>`. Turning it on backfills already-compressed images.
- **Auto-optimize** (default on): queued via WP-Cron a few seconds after upload, only when connected.
- **Bulk**: queue in one option, processed by admin polling and WP-Cron, with pause / resume / cancel / retry and 429 back-off.
- **Restore**: points the attachment back at the original upload and removes the compressed copy.
- **Uninstall**: removes settings, history and the key only when "Delete plugin data on uninstall" is on. Image files are kept.

## Files
```
filereducer-image-optimizer.php   bootstrap, hooks
uninstall.php                     opt-in data removal
includes/class-fr-installer.php   activation, history table (dbDelta)
includes/class-fr-settings.php    options and sanitizing
includes/class-fr-credentials.php encrypted key storage
includes/class-fr-api-client.php  FileReducer HTTP client
includes/class-fr-optimizer.php   compress / restore / serve / WebP pipeline
includes/class-fr-bulk.php        bulk queue
includes/class-fr-media.php       Media Library column, auto-optimize
includes/class-fr-webp.php        WebP paths and <picture> output
includes/class-fr-rest.php        REST API (filereducer/v1)
includes/class-fr-admin.php       settings page, notices
includes/class-fr-account.php     plan and credits
includes/class-fr-plans.php       plan catalog
includes/class-fr-history.php     history table
includes/class-fr-cli.php         WP-CLI commands
```
