# DCP Package Monitoring System

A local PHP 8 + SQLite monitoring application for recording Digital Computerization Program package receipts from 2018 onward.

## Run

Place the project under XAMPP's `htdocs` directory, start Apache, then open:

`http://localhost/dcp-portal/`

The SQLite database is created automatically at `data/dcp_monitor.sqlite` and the supplied school list is imported on first load.

## Main features

- Dashboard with coverage, package totals, open monitoring items, and yearly activity
- Searchable master registry of schools
- Receipt ledger supporting multiple packages and years per school
- Add, edit, delete, filter, and CSV export
- Annual and district coverage reports
# DCP Portal

The portal uses stable root entry points with internally organized page modules.

## Structure

- `index.php`, `admin-login.php`, `school-portal.php` — public entry points
- `pages/*.php` — administrator page modules in one shared pages folder
- `includes/bootstrap.php` — shared web bootstrap and asset helpers
- `lib/` — database and domain services
- `assets/css/` — shared styles and active visual theme
- `assets/js/` — shared browser behavior
- `assets/images/`, `assets/fonts/` — static media
- `scripts/` — command-line maintenance and import tools
- `data/` — runtime and source data; do not expose publicly
- `docs/` — maintenance and migration notes

See [the structural refactor record](docs/REFACTOR-2026-09-05.md) for compatibility
and verification details.

## Sign-in security

- A brand-new install creates one `admin` account with a random password, saved to
  `data/initial-admin-password.txt` (blocked from the web). Sign in, change it under
  Admin Users, then delete that file. Existing installs are not affected.
- Five failed sign-ins for the same account within 15 minutes lock that account for the
  rest of the window; twenty failures from one IP address lock that address. Attempts are
  stored in the `login_attempts` table and pruned after a day.
