<?php
/** General-purpose helpers shared by every entry point. */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function e(mixed $v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function app_tz(): DateTimeZone
{
    static $tz = null;
    if ($tz === null) {
        $name = function_exists('user_pref') ? (string)user_pref('timezone', '') : '';
        $name = $name !== '' ? $name : (string)cfg('APP_TIMEZONE', 'America/Denver');
        try {
            $tz = new DateTimeZone($name);
        } catch (Throwable) {
            $tz = new DateTimeZone('America/Denver');
        }
    }
    return $tz;
}

function fmt_dt(?string $utc, string $format = 'M j, Y g:i A'): string
{
    if ($utc === null || $utc === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(app_tz())->format($format);
    } catch (Throwable) {
        return $utc;
    }
}

/** Converts a local (business timezone) "Y-m-d H:i" or datetime-local string to UTC storage format. */
function local_to_utc(string $local): ?string
{
    try {
        $d = new DateTimeImmutable(str_replace('T', ' ', $local), app_tz());
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

function utc_to_local_input(?string $utc): string
{
    return $utc ? fmt_dt($utc, 'Y-m-d\TH:i') : '';
}

function money(int|float|string|null $cents): string
{
    $c = (int)$cents;
    return ($c < 0 ? '-' : '') . '$' . number_format(abs($c) / 100, 2);
}

function to_cents(string $v): int
{
    $v = preg_replace('/[^0-9.\-]/', '', $v) ?? '';
    return $v === '' ? 0 : (int)round(((float)$v) * 100);
}

function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function query(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function post_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? null;
    return is_string($v) && preg_match('/^-?\d+$/', trim($v)) ? (int)$v : $default;
}

function query_int(string $key, int $default = 0): int
{
    $v = $_GET[$key] ?? null;
    return is_string($v) && preg_match('/^-?\d+$/', trim($v)) ? (int)$v : $default;
}

function post_bool(string $key): int
{
    return isset($_POST[$key]) && $_POST[$key] !== '' && $_POST[$key] !== '0' ? 1 : 0;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function wants_json(): bool
{
    return (defined('DOWE_API') && DOWE_API)
        || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        || str_contains((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest')
        || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}

function json_out(array $data, int $code = 200): never
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function random_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

function slugify(string $s): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s) ?? ''));
    return trim($s, '-');
}

function str_limit(string $s, int $n = 120): string
{
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s;
}

function client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function is_local_request(): bool
{
    $ip = client_ip();
    $proxied = isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_X_REAL_IP']) || isset($_SERVER['HTTP_FORWARDED']);
    return !$proxied && in_array($ip, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
}

function valid_email(string $e): bool
{
    return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}

function phone_digits(string $p): string
{
    $d = preg_replace('/\D+/', '', $p) ?? '';
    return strlen($d) === 11 && $d[0] === '1' ? substr($d, 1) : $d;
}

function phone_e164(string $p): string
{
    $d = phone_digits($p);
    return strlen($d) === 10 ? '+1' . $d : '';
}

function phone_display(string $p): string
{
    $d = phone_digits($p);
    return strlen($d) === 10 ? sprintf('(%s) %s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6)) : $p;
}

function password_policy_errors(string $pw): array
{
    $err = [];
    if (strlen($pw) < 10) {
        $err[] = 'Password must be at least 10 characters.';
    }
    $classes = (preg_match('/[a-z]/', $pw) ? 1 : 0) + (preg_match('/[A-Z]/', $pw) ? 1 : 0)
        + (preg_match('/\d/', $pw) ? 1 : 0) + (preg_match('/[^A-Za-z0-9]/', $pw) ? 1 : 0);
    if ($classes < 3) {
        $err[] = 'Use at least three of: lowercase, uppercase, numbers, symbols.';
    }
    if (strlen($pw) > 200) {
        $err[] = 'Password is too long.';
    }
    return $err;
}

/* ---------- logging (never writes secrets) ---------- */

function log_redact(array $ctx): array
{
    foreach ($ctx as $k => $v) {
        if (preg_match('/pass|secret|token|key|cookie|session|credential|otp/i', (string)$k)) {
            $ctx[$k] = '[redacted]';
        } elseif (is_array($v)) {
            $ctx[$k] = log_redact($v);
        }
    }
    return $ctx;
}

function app_log(string $channel, string $level, string $message, array $ctx = []): void
{
    $channel = preg_match('/^(application|installation|security|backup)$/', $channel) ? $channel : 'application';
    $dir = storage_path('logs');
    if (!fs_ensure_dir($dir, 0750)) {
        return;
    }
    $line = sprintf("[%s] %s %s %s%s\n", gmdate('c'), strtoupper($level), client_ip(),
        str_replace(["\r", "\n"], ' ', $message), $ctx ? ' ' . json_encode(log_redact($ctx), JSON_UNESCAPED_SLASHES) : '');
    file_put_contents($dir . '/' . $channel . '.log', $line, FILE_APPEND | LOCK_EX);
}

/* ---------- flash messages ---------- */

function flash(string $type, string $message): void
{
    session_boot();
    $_SESSION['_flash'][] = ['t' => $type, 'm' => $message];
}

function flash_render(): string
{
    session_boot();
    $html = '';
    foreach ($_SESSION['_flash'] ?? [] as $f) {
        $icon = ['success' => '✔', 'error' => '✖', 'warning' => '⚠', 'info' => 'ℹ'][$f['t']] ?? 'ℹ';
        $html .= '<div class="alert alert-' . e($f['t']) . '" role="' . ($f['t'] === 'error' ? 'alert' : 'status') . '"><span aria-hidden="true">' . $icon . '</span> <span>' . e($f['m']) . '</span></div>';
    }
    unset($_SESSION['_flash']);
    return $html;
}

function status_badge(string $status): string
{
    $map = ['new' => 'info', 'pending' => 'warning', 'pending_review' => 'warning', 'awaiting_customer' => 'warning',
        'quote_provided' => 'info', 'quote_accepted' => 'success', 'scheduled' => 'info', 'assigned' => 'info', 'en_route' => 'warning',
        'arrived' => 'warning', 'in_progress' => 'warning', 'completed' => 'success', 'cancelled' => 'error', 'paid' => 'success',
        'unpaid' => 'error', 'partial' => 'warning', 'draft' => 'muted', 'sent' => 'info', 'approved' => 'success', 'rejected' => 'error',
        'open' => 'info', 'closed' => 'muted', 'resolved' => 'success', 'confirmed' => 'success', 'requested' => 'warning', 'active' => 'success',
        'suspended' => 'error', 'urgent' => 'error', 'high' => 'warning', 'normal' => 'info', 'low' => 'muted', 'online' => 'success',
        'away' => 'warning', 'offline' => 'muted', 'waiting' => 'warning', 'ok' => 'success', 'failed' => 'error', 'success' => 'success',
        'void' => 'muted', 'overdue' => 'error', 'rescheduled' => 'info', 'reported' => 'error'];
    $cls = $map[$status] ?? 'muted';
    return '<span class="badge badge-' . $cls . '">' . e(ucwords(str_replace('_', ' ', $status))) . '</span>';
}

function request_statuses(): array
{
    return ['new' => 'New Request', 'pending_review' => 'Pending Review', 'awaiting_customer' => 'Awaiting Customer Response',
        'quote_provided' => 'Quote Provided', 'quote_accepted' => 'Quote Accepted', 'scheduled' => 'Scheduled',
        'assigned' => 'Employee Assigned', 'en_route' => 'En Route', 'arrived' => 'Arrived', 'in_progress' => 'Service In Progress',
        'completed' => 'Completed', 'cancelled' => 'Cancelled'];
}

/** Dark + light logo variants; CSS shows the one that suits the active theme. */
function logo_img(string $class = 'logo', int $width = 220): string
{
    $alt = e(company_name()) . ' logo';
    return '<img class="' . e($class) . ' logo-dark" src="' . e(asset('images/branding/logo-dark.png')) . '" alt="' . $alt . '" width="' . $width . '" height="' . (int)($width / 2) . '">'
        . '<img class="' . e($class) . ' logo-light" src="' . e(asset('images/branding/logo-light.png')) . '" alt="' . $alt . '" width="' . $width . '" height="' . (int)($width / 2) . '">';
}

/* ---------- asset links ---------- */

function css_links(array $extra = []): string
{
    $files = array_merge(['variables', 'themes', 'dark-mode', 'light-mode', 'styles', 'components', 'forms', 'agent-responses'], $extra, ['responsive']);
    $html = '';
    foreach ($files as $f) {
        $html .= '<link rel="stylesheet" href="' . e(asset('css/' . $f . '.css')) . '">' . "\n";
    }
    return $html . '<link rel="stylesheet" href="' . e(asset('css/print.css')) . '" media="print">' . "\n";
}

/** Standalone, dependency-free status screen (installer lock, recovery, maintenance, errors). */
function status_page(int $code, string $title, string $bodyHtml, string $kind = 'info', string $actionsHtml = ''): never
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
    $icons = ['lock' => '🔒', 'warning' => '⚠', 'error' => '✖', 'info' => 'ℹ'];
    echo '<!doctype html><html lang="en" ' . theme_html_attrs() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' | ' . e(company_name()) . '</title><meta name="robots" content="noindex,nofollow">'
        . theme_head_snippet() . css_links(['installer']) . '</head><body class="installer-body"><main class="status-screen" id="main">'
        . '<div class="card status-card"><img class="status-logo" src="' . e(asset('images/branding/logo-small.png')) . '" alt="' . e(company_name()) . ' logo" width="320" height="160">'
        . '<div class="status-icon status-' . e($kind) . '" aria-hidden="true">' . ($icons[$kind] ?? 'ℹ') . '</div><h1>' . e($title) . '</h1>'
        . $bodyHtml . ($actionsHtml !== '' ? '<div class="btn-row">' . $actionsHtml . '</div>' : '')
        . '<div class="status-theme">' . theme_switcher_html() . '</div></div></main>'
        . '<script src="' . e(asset('js/theme.js')) . '" defer></script></body></html>';
    exit;
}

function render_error_page(int $code): never
{
    $titles = [403 => 'Access denied', 404 => 'Page not found', 500 => 'Something went wrong', 503 => 'Temporarily unavailable'];
    $msgs = [403 => 'You do not have permission to view this page.', 404 => 'The page you requested could not be found.',
        500 => 'An unexpected error occurred. It has been logged. Please try again shortly.', 503 => 'The site is temporarily unavailable. Please try again soon.'];
    status_page($code, $titles[$code] ?? 'Error', '<p>' . e($msgs[$code] ?? 'An error occurred.') . '</p>', 'error',
        '<a class="btn btn-primary" href="' . e(url('')) . '">Return home</a>');
}
