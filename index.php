<?php
/**
 * Public entry point and front controller.
 * Routes are served from a validated allowlist (no arbitrary file inclusion).
 * A fresh, genuinely uninstalled application is redirected to the installer by the bootstrap gate.
 */
declare(strict_types=1);

// Public API discovery alias; direct /api/*.php endpoints remain available.
if (array_key_exists('api', $_GET)) {
    $api = is_string($_GET['api']) ? $_GET['api'] : 'invalid';
    if ($api === '' || $api === 'schema') {
        require __DIR__ . '/api/' . ($api === 'schema' ? 'schema.php' : 'index.php');
        exit;
    }
    define('DOWE_API', true);
    require __DIR__ . '/assets/extras/bootstrap.php';
    json_out(['ok' => false, 'error' => 'Unknown API discovery resource.'], 404);
}

require __DIR__ . '/assets/extras/bootstrap.php';

/** route slug => page file inside pages/ */
$routes = [
    '' => 'home', 'home' => 'home', 'about' => 'about', 'services' => 'services', 'personal' => 'personal', 'small-business' => 'small-business',
    'website-creation' => 'website-creation', 'emergency' => 'emergency', 'service-areas' => 'service-areas', 'service-request' => 'service-request',
    'track-request' => 'track-request', 'appointments' => 'appointments', 'employees' => 'employees', 'contact' => 'contact',
    'contact-employee' => 'contact-employee', 'contact-webmaster' => 'contact-webmaster', 'reviews' => 'reviews', 'write-review' => 'write-review',
    'faq' => 'faq', 'login' => 'login', 'register' => 'register', 'forgot-password' => 'forgot-password', 'reset-password' => 'reset-password',
    'settings' => 'settings', 'appearance' => 'appearance', 'privacy' => 'privacy', 'terms' => 'terms', 'cancellation' => 'cancellation',
    'refund-policy' => 'refund-policy', 'authorization' => 'authorization', 'accessibility' => 'accessibility', 'maintenance' => 'maintenance',
    '403' => '403', '404' => '404', '500' => '500', 'logout' => 'logout', 'sitemap' => 'sitemap', 'file' => 'file', 'document' => 'document',
];

$route = strtolower(trim((string)($_GET['route'] ?? ''), '/'));
if (!preg_match('/^[a-z0-9\-]{0,60}$/', $route) || !array_key_exists($route, $routes)) {
    $route = '404';
}
$GLOBALS['route'] = $route;

// Maintenance mode (never blocks sign-in or staff).
try {
    if (!in_array($route, ['login', 'logout', 'maintenance', 'sitemap', 'forgot-password', 'reset-password'], true)
        && db_val("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'") === '1'
        && !can('maintenance.manage') && !can('dashboard.admin')) {
        $route = 'maintenance';
    }
} catch (Throwable) {
    // ignore: the installation gate has already validated the database
}

$page = __DIR__ . '/pages/' . $routes[$route] . '.php';
if (!is_file($page)) {
    render_error_page(404);
}
if ($route === '404') {
    http_response_code(404);
} elseif ($route === '403') {
    http_response_code(403);
} elseif ($route === '500') {
    http_response_code(500);
} elseif ($route === 'maintenance') {
    http_response_code(503);
    header('Retry-After: 600');
}
require $page;
