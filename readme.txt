=== Copy Posts Between Sites ===
Contributors: codelibry
Tags: export, import, migration, acf, wpml
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Move selected posts, pages and custom posts between sites, together with their meta, ACF references, media files and WPML translations.

== Description ==

Copy Posts Between Sites copies hand-picked posts, pages and custom posts from one WordPress site to another in a single zip file.

* Export any post type: pick posts from a list or type their IDs.
* All post meta travels with the post, including ACF fields inside repeaters, flexible content and clones.
* Images and files referenced by the featured image or by ACF image, file and gallery fields are included automatically.
* Optionally include posts referenced by ACF post object, relationship and page link fields.
* Post IDs in references are remapped to the new IDs on the target site.
* Links to the source site are rewritten to the target site.
* WPML languages and translation groups are kept.
* Choose what happens when a post already exists: skip it, overwrite it or create a copy.
* Large files are uploaded in small chunks, so web server upload limits do not get in the way.

The plugin adds a page under Tools > Copy Posts. It does not contact any external service.

= Security =

* Export needs the `export` capability.
* Import needs the `import`, `upload_files` and `unfiltered_html` capabilities, because it writes raw content, meta and files. On multisite, only super admins can import.
* Imported files must have a name and type the target site accepts for upload. Existing files are never overwritten.
* Serialized PHP objects in imported meta are rejected.

Only import zip files from sources you trust.

== Installation ==

1. Install and activate the plugin on both sites.
2. On the source site, open Tools > Copy Posts, select posts and click "Export selected".
3. On the target site, open Tools > Copy Posts, choose the zip and click "Import".

The PHP zip extension (ZipArchive) is required.

== Frequently Asked Questions ==

= Which posts count as "already existing"? =

Posts with the same post type, slug and (with WPML) language. Media files are matched by their path in the uploads folder.

= Why was an SVG file skipped? =

Files are imported only if the target site accepts that file type for upload. Enable SVG uploads on the target site first.

== Screenshots ==

1. Export: pick posts of any type and download them as one zip.
2. Import: upload the zip and choose what to do with posts that already exist.
3. Import log: every post and file that was created, updated or skipped.

== Changelog ==

= 1.1.0 =
* Renamed from Content Transfer to Copy Posts Between Sites.
* Security: import requires the unfiltered_html capability, rejects serialized PHP objects and validates every manifest field and file name.
* Security: SVG and other files are imported only when the site accepts that file type.
* Fix: import on hosts with several web servers failed with "uploaded file not found". Uploads in progress and exports being built are now kept in wp-content/uploads/copy-posts-between-sites instead of the server temp folder.
* Fix: backslashes in post content (for example in block attributes) are kept.
* Translation ready.

= 1.0.0 =
* First release.
