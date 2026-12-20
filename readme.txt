=== FileReducer – Image Optimizer ===
Contributors: filereducer
Tags: image optimization, compress images, webp, performance, media
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compress JPG, PNG and WebP images in your Media Library, in bulk or on upload. Originals are kept. Free account available.

== Description ==

FileReducer makes the images in your Media Library smaller, so your pages have less to load. Compression runs on FileReducer's servers, not on your hosting. Your original uploads are kept.

This is the official plugin for [FileReducer](https://filereducer.com/en). You need a FileReducer account. The free account includes 50 credits a month.

= What it does =

* **Optimizes new uploads** in the background after you connect. You can turn this off.
* **Optimizes your existing library** in one run. You can pause, resume and retry.
* **Optimizes single images** from the Media Library.
* **Restores the original** with one click.
* **Creates WebP copies** if you want them, and serves them with a normal image as a fallback.
* **Offers three compression levels**: Best Quality, Balanced and Smaller Size.
* **Supports JPG, PNG and WebP** images.
* **Works with WP-CLI**: `wp filereducer connect|status|optimize|bulk|restore|disconnect`

= How it works =

1. Install the plugin and open Settings > FileReducer.
2. Click "Connect account" and approve your site on filereducer.com.
3. Open Bulk Optimize to compress the images you already have.

The [plugin documentation](https://filereducer.com/en/docs/wordpress-plugin) explains each step.

= Credits =

Credits are based on file size: one credit covers 50 MB of images. Thumbnails are not charged. If you need more than the free account includes, see [plans and credit packs](https://filereducer.com/en/pricing).

= Your original files =

The compressed copy is saved separately and your upload is never overwritten. By default, your pages and Media Library use the compressed copy. Turn off "Use compressed URLs" in Settings to use the originals again.

== External services ==

This plugin connects to FileReducer to compress images. Compression is not possible without it. No images are sent, and no requests are made in the background, until you connect an account. The only exception is the "Run diagnostics" button in Settings, which contacts the API when you click it.

It uses these addresses:

* API: https://api.filereducer.com
* Account: https://app.filereducer.com
* Sign-in page: https://filereducer.com

What is sent, and when:

* **When an image is optimized** (manually, in bulk, or on upload if auto-optimize is on): the image file, its file name and the chosen quality are sent to https://api.filereducer.com. FileReducer keeps these files for your plan's retention period, then deletes them.
* **When you connect an account**: you sign in on https://filereducer.com. WordPress then sends a one-time code and this site's URL to https://app.filereducer.com/api/connect/exchange. A key limited to this site is returned. Your password is never stored in WordPress.
* **When you open a FileReducer admin page after connecting**: the plugin asks https://api.filereducer.com for your current plan and credit balance (cached for 5 minutes), and https://api.filereducer.com/api/plans for the public plan list (cached for 1 hour).
* **When you click "Run diagnostics"**: a status check is sent to https://api.filereducer.com. This also works before you connect.
* **When you disconnect**: https://api.filereducer.com is asked to revoke this site's key.

These requests include this site's URL, the plugin version and, once connected, this site's key. The exception is the public plan list request, which includes only the plugin version.

No analytics, tracking or admin email address are sent.

The service is provided by FileReducer: [Terms of Service](https://filereducer.com/en/legal/terms) and [Privacy Policy](https://filereducer.com/en/legal/privacy-policy).

== Installation ==

= Install from WordPress =

1. Go to Plugins > Add Plugin and search for "FileReducer".
2. Find "FileReducer – Image Optimizer", click Install Now, then Activate.

= Connect your account =

1. Go to Settings > FileReducer and click "Connect account".
2. Sign in, or create a free account, on filereducer.com.
3. Check the site address and click "Approve and connect".

Your site must use HTTPS. A local test site can use HTTP on localhost.

= Optimize your images =

1. New uploads are optimized automatically after you connect.
2. To compress the images you already have, open Bulk Optimize and start the run.

= Install from a zip file =

Download the zip from this page. Go to Plugins > Add Plugin > Upload Plugin, choose the file, then install and activate it.

== Frequently Asked Questions ==

= Do I need an account? =
Yes. Connect your site to a FileReducer account. The free account includes 50 credits a month.

= Are my original images safe? =
Yes. The compressed copy is saved separately and your upload is never overwritten. You can go back to the original from the Media Library.

= Which image formats are supported? =
JPG, PNG and WebP. SVG and GIF files are skipped.

= Where can I find help? =
See the [plugin documentation](https://filereducer.com/en/docs/wordpress-plugin), or ask in the support forum on this page.

= What happens when my credits run out? =
Optimization pauses until your credits reset or you upgrade. Nothing on your site is changed or removed.

= What happens on uninstall? =
Your original images and the optimized copies stay. Settings, history and the site key are removed if "Delete plugin data on uninstall" is enabled.

== Screenshots ==

1. Dashboard: storage saved, credits and recent activity.
2. Media Library: optimize or restore any image from its own row.
3. Bulk Optimize: compress the whole library in one run.
4. History: the latest result for each image.
5. Settings: compression level, auto-optimize, WebP and compressed URLs.

== Changelog ==

= 1.0.2 =
* Security: a site can be connected only from its own WordPress admin, by the administrator who started the connection. The public connect endpoint was removed.
* Fixed: creating an account from the plugin now returns to the approve page for this site.
* Corrected the text about how long FileReducer keeps images: for your plan’s retention period.
* Plan, credit pack and credit cost text now matches the current FileReducer plans. The bulk screen estimates credits from file size.
* Updated the author link.
* Removed unused code.

= 1.0.1 =
* Fixed a fatal error when optimizing from the Media Library, in bulk or on upload.
* An image no longer stays on "Optimizing…" if a request stops early.
* No image is sent to FileReducer before the site is connected.
* Deleting an image also removes its compressed copy, or the original upload when the compressed copy is served.
* Restore removes the unused compressed copy and brings back the original thumbnail list.
* Settings save as soon as you change them.
* Auto-optimize and “Use compressed URLs” are on by default for new installs. Nothing is sent before the site is connected.
* A dismissible notice on the Plugins screen links to Connect until the site is connected.
* Turning WebP off stops serving WebP copies right away. Turning it on creates WebP copies for images that are already compressed, with no credits used.
* Fixed a PHP warning when making WebP from palette PNG files with GD.
* Fixed: optimizing an image uploaded as WebP no longer removes its compressed file.
* Deleting an image also removes thumbnails made from its compressed copy.
* Deactivate and uninstall remove every scheduled FileReducer task, including per-image auto-optimize events.
* A clear message when FileReducer returns a file that is not a valid image, without repeated retries.
* Library totals refresh as soon as an image is uploaded or deleted.
* PHP 8.4 compatibility and prefixed transient names.
* WebP copies are saved in uploads/FileReducer/ next to the compressed file (photo.jpg → photo.jpg.webp).
* Use compressed URLs updates existing images in batches, and turning it off points URLs back without rewriting the original upload.
* Restore points the Media Library entry back at the original file. It does not write that file into the uploads folder.

= 1.0.0 =
* Initial release.
