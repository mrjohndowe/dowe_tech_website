# Dowe Technologies, LLC - website & management platform

PHP 8.2+ (8.5 target) · SQLite (primary) · MySQL/MariaDB (alternative engine & backup mirror) · Apache/XAMPP · dark mode by default · no Node.js, Docker or paid services.

## Quick start
1. Copy this folder to your Apache document root (e.g. `B:\htdocs\doweTech`), start Apache.
2. Open `http://127.0.0.1/doweTech/` → you are redirected to `/installer/` on a fresh install.
3. Complete the wizard; the installer writes `config.php`, creates the database and finally `storage/config.lock`.
Details: `docs/INSTALLATION.md`. Development server: `php -S 127.0.0.1:8080 router.php`.

## Highlights
Public site (home, services, Website Creation budget promise, emergency, service areas, request/track, appointments, employees, contact employee/webmaster, native reviews, FAQ, legal pages, live chat), customer/employee/webmaster/admin dashboards, estimates & invoices (print + PDF), payments, backups, updates, audit logs, theme system (dark/light/system, persisted in localStorage or per-user in the database).

## Notes on the specification
* The file tree lists `congig.php.example`; the real name `config.php.example` is used. The spec names several SQLite locations; the installer default is `storage/database/sqlite/data.sqlite` (configurable).
* The telephone is `719-627-5235`; the sample table's `888-555-1212` is a placeholder. The ZIP default is `81003` (config) - the street address is hidden unless the owner enables it.
* Business hours and service areas pre-filled in the installer are **suggestions** that the owner must confirm; legal policies are published only after owner approval.
* Third-party review API retrieval is not implemented (native reviews only) - see `docs/GOOGLE-REVIEWS.md`.

## Tests (`tests/`)
`php tests/installation/http-install-test.php <url>` (full wizard + lock checks), `bash tests/installation-lock/lock-tests.sh <url>` (tamper scenarios), `php tests/functionality/flows.php <url>` (45 business-flow checks), `php tests/functionality/smoke-pages.php <url> <user> <pass>` (every page). Use a disposable copy; `tests/reset-instance.sh` restores a fresh state.
Verified on PHP 8.2 (CLI built-in server, SQLite). The Windows/XAMPP, PHP 8.5 and MySQL/MariaDB paths were written to spec but could not be executed in the build sandbox - run the test scripts on your target stack before go-live.

## Integration API
Create scoped booking/calendar API keys in Admin → Integrations, or use the existing session-based API. Optional local Ollama AI assistance is available in the same admin page. See [docs/INTEGRATION-API.md](docs/INTEGRATION-API.md).

