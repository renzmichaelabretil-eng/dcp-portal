# Updating the existing Hostinger portal

1. Back up the existing website files and database in hPanel.
2. Open the document root assigned to dcpportal.depedleytedivision.com (usually public_html for that site). Locate the existing index.php.
3. Upload dcp-hostinger-fix-2026-09-05.zip and extract its CONTENTS directly beside that index.php. Overwrite matching code files. Do not put the files in an extra DCP folder. Confirm pages/personnel-directory.php and includes/bootstrap.php were replaced, and enable hidden-file display to confirm .htaccess and .user.ini were extracted.
4. If the server already has a custom .htaccess, preserve its domain-specific rules and merge the supplied DirectoryIndex and cache settings.
5. Clear the website cache in Hostinger Cache Manager. If Hostinger CDN is enabled, flush its cache too. Refresh the browser with Ctrl+F5. PHP may take several minutes to reload .user.ini settings.
6. Reopen /index.php?page=personnel-directory&type=all after signing in.

The archive updates code and assets only. It excludes config credentials, data, uploads, sessions, SQL dumps, and backups. Preserve those live files. This is an update archive for an existing installation, not a fresh-install package.

## Why uploading files can still show old content

- Files extracted to an extra directory do not replace the files served by the domain.
- Cached HTML can keep referencing old styles. The bootstrap now sends no-store and LiteSpeed no-cache headers.
- Styles/scripts previously used file timestamps for their version. They now use content hashes, so changed contents get a different URL even if timestamps are preserved.
- DirectoryIndex now selects index.php; default.php also opens the portal instead of the Hostinger placeholder.
- PHP opcode caching now checks file changes on every request, where the host allows these settings.

## Missing personnel records or totals

Local XAMPP defaults to data/dcp_monitor.sqlite. Hostinger can use MySQL via config/database.php or environment variables. Uploading PHP, SQLite, or an SQL file does not import records into MySQL. The personnel directory reads school_personnel from the configured database.

Do not import the old bundled SQL dump over an active live database. For record synchronization, first back up both databases and reconcile the intended local changes with live edits. No database synchronization is performed by this update.

## Verification

Use browser developer tools: the PHP response should include Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0. CSS and JS URLs should have a 16-character content hash after ?v=. If those are missing after cache clearing, check the domain's document root and extracted files.
