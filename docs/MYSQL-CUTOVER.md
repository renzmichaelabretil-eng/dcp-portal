# MySQL cutover

The portal now requires MySQL and will never fall back to a SQLite file.

Before replacing lib/db.php on Hostinger:

1. Back up BOTH the live data/dcp_monitor.sqlite file and the existing MySQL database. The recent screenshots confirm the portal has been using SQLite. Its current records may differ from the local copy.
2. Export that LIVE SQLite database to MySQL using scripts/export_hostinger_mysql.php in a safe local working copy containing the live SQLite file. Do not replace the workspace database to do this. The exporter emits DROP TABLE statements, so import into a new, empty MySQL database.
3. Import the generated SQL into the new MySQL database through phpMyAdmin and compare table/record counts with the live SQLite source.
4. Create config/database.php using config/database.example.php as a template and set the new database's real hostname, port, database, username and password. Do not overwrite a valid live configuration with local settings.
5. Upload lib/db.php, then verify sign-in, personnel records, saves and reports. Run the deployment updater only after the cutover is verified.
6. Keep the SQLite backup until all records have been verified. It is no longer used by the portal.

Do not import a local full database over the live database; it may lose recent live changes. Existing SQL deployment patches alone do not migrate the live SQLite database.
