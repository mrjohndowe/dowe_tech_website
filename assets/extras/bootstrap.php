<?php
/**
 * Application bootstrap. Every entry point (public router, dashboards, API, installer, CLI)
 * includes this file first. It loads the shared modules and enforces installation state.
 *
 * DOWE_CONTEXT: "app" (default) | "installer" | "cli"
 */
declare(strict_types=1);

if (defined('DOWE_BOOT')) {
    return;
}
define('DOWE_BOOT', true);
if (!defined('DOWE_CONTEXT')) {
    define('DOWE_CONTEXT', PHP_SAPI === 'cli' ? 'cli' : 'app');
}
define('APP_ROOT', rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/'));

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('Dowe Technologies requires PHP 8.2 or newer (PHP 8.5 recommended).');
}

$__dowe = __DIR__;
foreach (['paths', 'version', 'environment', 'config', 'functions', 'security', 'database', 'config-lock', 'installation', 'installation-guard',
    'xampp', 'preferences', 'theme'] as $__m) {
    require_once $__dowe . '/' . $__m . '.php';
}

/** Loads optional heavy modules on demand: use_extras('crud', 'billing'). */
function use_extras(string ...$names): void
{
    foreach ($names as $n) {
        if (preg_match('/^[a-z\-]+$/', $n)) {
            require_once __DIR__ . '/' . $n . '.php';
        }
    }
}

error_reporting(E_ALL);
$__debug = cfg_bool('APP_DEBUG', false);
ini_set('display_errors', $__debug ? '1' : '0');
ini_set('log_errors', '1');
fs_ensure_dir(storage_path('logs'), 0750);
ini_set('error_log', storage_path('logs/application.log'));

$__tz = (string)cfg('APP_TIMEZONE', 'America/Denver');
date_default_timezone_set(in_array($__tz, DateTimeZone::listIdentifiers(), true) ? $__tz : 'America/Denver');

set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    app_log('application', 'warning', "PHP[$no] $str @" . basename($file) . ':' . $line);
    return !cfg_bool('APP_DEBUG', false);
});

set_exception_handler(static function (Throwable $e): void {
    app_log('application', 'error', get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    if (headers_sent()) {
        exit;
    }
    if (wants_json()) {
        json_out(['ok' => false, 'error' => cfg_bool('APP_DEBUG', false) ? $e->getMessage() : 'Server error.'], 500);
    }
    render_error_page($e instanceof DatabaseUnavailable ? 503 : 500);
});

if (DOWE_CONTEXT !== 'cli') {
    send_security_headers();
    session_boot();
}

if (DOWE_CONTEXT === 'cli') {
    foreach (['authentication', 'permissions', 'notifications', 'mailer', 'forms'] as $__m) {
        require_once $__dowe . '/' . $__m . '.php';
    }
}

if (DOWE_CONTEXT === 'app') {
    installation_gate(defined('DOWE_API') ? 'api' : 'web');
    foreach (['authentication', 'permissions', 'notifications', 'mailer', 'header', 'footer', 'navigation', 'forms'] as $__m) {
        require_once $__dowe . '/' . $__m . '.php';
    }
    // Only explicitly scoped integration operations can authenticate without a browser session.
    $integrationAuth = false;
    if (defined('DOWE_API')) {
        use_extras('api-keys');
        $integrationAuth = integration_key_auth();
    }
    if (is_post() && !$integrationAuth) {
        csrf_require();
    }
}
unset($__m, $__dowe, $__debug, $__tz);
