# Environment & configuration
Single source of truth: `config.php.example` (template/defaults) → generated `config.php` (guarded PHP file holding KEY=VALUE text; never executed as code).

**Precedence (highest first):** OS environment variable `DOWE_<KEY>` > `config.php` > template defaults. Protected keys (`APP_INSTALLED`, `APP_KEY`, `INSTALLER_*`, passwords) ignore OS overrides. Public company values edited in **Admin → Business settings** are stored in `business_settings` and override `COMPANY_*` (accessor `biz()`). Installation state is **never** derived from `APP_INSTALLED`/`INSTALLER_ENABLED` alone.

Sensitive values stay server-side; `config.php` is denied by `.htaccess` and guarded in PHP. Admin → Environment edits a validated whitelist and forces the lock-related keys to their locked values.

Variable groups: application, installer (informational), XAMPP, theme, company, location, employee contact, webmaster contact, SQLite, MySQL/MariaDB, backups, chat/retention, mail, GitHub updates - see `config.php.example`.

### SMTP certificate errors
Set `MAIL_CA_FILE` to a local readable PEM CA bundle only when the default PHP CA trust does not validate the SMTP certificate. The path can be absolute or relative to the application root. Never disable certificate/hostname verification or import a certificate from an untrusted source. If a trusted local mail-scanning product intercepts TLS, use its certificate from the verified operating-system trust store alongside the standard public CA bundle, or arrange an approved SMTP scanning exception. Keep machine-specific CA bundles under protected `storage/certificates/` and out of Git. Clear `MAIL_CA_FILE` to use the normal PHP trust store.
