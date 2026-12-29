=== VinayPN Migration & Backup – Migrate, Clone & Move Sites ===
Contributors: vinay-pn
Tags: migration, backup, migrate, clone, restore
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Migrate, clone or back up any WordPress site of any size, free. Direct site-to-site transfer, no upload limit, safe search & replace, one-click undo.

== Description ==

**VinayPN Migration & Backup** is a free WordPress migration and backup plugin. Migrate a site to a new host, clone it to a staging subdomain, move it between a subfolder and a main domain, or keep scheduled backups you can restore in one click.

**Why site owners choose it**

* **Free, with no size limit.** There is no paid version and no limit on site, file or database size.
* **Server to server.** Paste a key and the old site sends everything straight to the new one.
* **Works on cheap hosting.** Small upload limits and short time limits do not stop it.
* **Safe.** Your live database is replaced only at the very end, and an import can be undone in one click.

Developed by [Vinay PN](https://vinaypn.org/), WordPress sites & SEO expert.

VinayPN Migration moves a whole WordPress site — files, database, media, plugins and themes — to a new address or a new host. It is built for real-world hosting: big sites, small upload limits, short timeouts and flaky connections.

= Three ways to move =

* **Send straight to the new site.** Install VinayPN Migration on the new site, copy its key, paste it on the old site. The old site sends everything directly. Nothing goes through anyone else's servers.
* **Download one file** (.vpnm) and upload it on the new site.
* **Import from a link** (Dropbox, Google Drive, another server) or from a file you put on the server by FTP.

= Built for big sites =

* **No size limit.** Files are uploaded in small pieces, so the PHP upload limit of your host does not matter. Tested with a 2.2 GB single file and a 768 MB database table (524,288 rows), both copied byte-for-byte.
* **Never times out.** Work is split into short steps that each finish well inside the host's time limit. Progress is saved after every step.
* **Survives dropped connections.** If your internet drops or you reload the page, the upload or migration continues from where it stopped.
* **Own archive format** with no 4 GB or file-count limits and no dependency on the ZIP extension.

= Any address change =

* Main domain ↔ subdomain ↔ subfolder, http ↔ https, www ↔ non-www, different server paths and table prefixes.
* **Safe search & replace**: serialized PHP data (widgets, theme and plugin settings), JSON-escaped links (page builders such as Elementor and Gutenberg blocks) and URL-encoded links are all updated correctly. Serialized data is rewritten with a parser, so objects are never unserialized.
* Permalinks and .htaccess are rebuilt for the new address automatically; caches and page-builder CSS are cleared.

= Safe by design =

* The database is loaded into temporary tables first. Your live database is only switched over at the very end, in one atomic step.
* **One-click undo** of an import.
* Optional automatic backup of the destination before it is replaced.
* Backups are stored in a protected folder with unguessable names, and downloaded only by administrators.
* Direct transfers are signed (HMAC-SHA256) with a secret key that expires after 24 hours.

= Backups =

* Back up now or on a schedule (daily or weekly), keep the newest N copies.
* Restore any backup in one click.
* Leave out media, plugins, themes, revisions, spam comments or any folder.

= For developers =

* WP-CLI: `wp vinaypn export`, `wp vinaypn import <file>`, `wp vinaypn list`, `wp vinaypn undo`.
* Documented, streamable archive format.
* Filters: `vpnm_default_excludes`, `vpnm_step_seconds`, `vpnm_remote_sslverify`.

= Connections to other servers =

This plugin contacts another server only when you ask it to:

* **Send straight to the new site:** the old site sends the backup to the WordPress site whose key you pasted (that site's admin-ajax.php). Requests are signed with HMAC-SHA256 using the key's secret.
* **Bring a site here → From a link:** the site downloads the backup file from the link you entered.

No data is sent to the plugin author or any other third party, and nothing is tracked.

== Installation ==

1. Install and activate VinayPN Migration on the site you want to move, and on the new site.
2. On the new site open **VinayPN Migration → Bring a site here** and copy the key.
3. On the old site open **VinayPN Migration → Move this site**, paste the key and click **Start moving**.

To use a file instead: **Move this site → Download a file** on the old site, then **Bring a site here → Upload a file** on the new site.

== Frequently Asked Questions ==

= How do I migrate WordPress to a new host? =

Install VinayPN Migration on both sites. On the new site open **Bring a site here** and copy the key. On the old site open **Move this site**, paste the key and click **Start moving**. Files, database, media, plugins and themes are copied, and links are changed to the new address.

= Can I clone my site to a staging site? =

Yes. Install WordPress on the staging address (for example a subdomain or a subfolder), add VinayPN Migration, and move a copy of the live site there. The live site is not changed.

= Is it really free? =

Yes. There is no paid version, no upsell and no size limit.

= Should I use a key or a file? =

Use the key (Send straight to the new site) whenever both sites are online. It is the fastest way: the data goes from server to server once, at data-centre speed, and nothing passes through your own computer.

Use a file when the old server cannot reach the new one: the new site is on your own computer (Local, XAMPP, MAMP), behind a login wall, password protection or a firewall, or not online yet. A file is also the right choice when you want a copy to keep.

= Is there a size limit? =

No. The plugin sets no limit on site size, file size, file count or database size. You only need enough free disk space: about the size of your site on the old server (for the backup file) and about twice the size on the new server (the backup file plus the unpacked site). Use "Delete the backup file after importing" to free the space afterwards.

= My host's upload limit is 2 MB. Will it work? =

Yes. VinayPN Migration uploads in pieces smaller than your host's limit.

= Do I need to change anything after moving to a subfolder or subdomain? =

No. Links, permalinks and .htaccess are updated for the new address. Log in with the username and password of the site you moved.

= Can I undo an import? =

Yes. After an import, the previous database is kept and can be restored with one click until you choose to remove it. Files replaced by the import are not undone; tick "Save a backup of this site first" to be able to restore everything.

= Does my data go through a third party? =

No. Direct transfers go straight from your old server to your new server.

= Is multisite supported? =

Not yet. VinayPN Migration moves single sites.

= Which files are left out? =

Caches, logs, version-control folders, node_modules and other backup plugins' archives are skipped automatically. WordPress core files and wp-config.php are never copied: the new site keeps its own.

= Where can I get help? =

Visit https://vinaypn.org/ or open a topic in this plugin's support forum. Please include the text from the Details section of the progress window.

== Screenshots ==

1. Home: move this site, bring another site in, or back it up.
2. Move this site: send it straight to the new site with a key, or download one file.
3. Bring a site here: use a key, upload a file, import from a link or from a file already on the server.
4. Backups: download, restore or delete, and set automatic backups.
5. A finished backup, ready to download.

== Changelog ==

= 1.0.4 =
* Security: the work folder that holds the database copy while a backup is made now has a 32-character random name.
* Security: a backup imported with WP-CLI is copied under a random .vpnm name, and the copy is removed afterwards. The original file is not touched.
* Security: uploaded backups, and backups added by FTP, get a random name that keeps nothing of the original extension.
* Security: the database copy of a cancelled or failed backup is deleted at once.
* Unfinished transfers and downloads are cleaned up after two days, and all work files are removed when the plugin is deleted.
* Clear message when a backup file cannot be saved.

= 1.0.3 =
* Security: every database query that uses a table or column name now goes through $wpdb->prepare() with the %i identifier placeholder, and table and column names read from a backup are validated.
* Uploaded and downloaded backups get a long random name.
* Requires WordPress 6.2 or later.

= 1.0.2 =
* Security: files are never read or written through symbolic links, and every path is checked to stay inside its folder.
* Media, plugins and themes kept outside wp-content (custom locations) are now backed up and restored to the right place.
* Upload work files get random names; unfinished uploads are cleaned up after two days.
* .htaccess is rewritten on the first dashboard visit after an import.

= 1.0.1 =
* Fixed: cancelling an import while files were being placed could be ignored, and the import finished anyway.
* Clearer messages when a task is cancelled or fails: they now say exactly what may have changed.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.4 =
Safer names for work files and imported backups. Recommended for all users.

= 1.0.3 =
Safer database queries during import and restore. Recommended for all users.

= 1.0.2 =
Security hardening for file paths and uploads. Recommended for all users.

= 1.0.1 =
Fixes Cancel being ignored during an import. Update recommended.

= 1.0.0 =
First release.
