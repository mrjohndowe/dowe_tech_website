<?php
/** Scoped integration credentials. Raw secrets are displayed only at creation. */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function integration_key_scope(): ?string
{
    $file = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $action = query('action', $file === 'booking.php' ? 'book' : ($file === 'calendar.php' ? 'list' : 'slots'));
    if (in_array($file, ['appointments.php', 'booking.php'], true) && $action === 'book' && is_post()) {
        return 'booking.write';
    }
    if (in_array($file, ['appointments.php', 'calendar.php'], true) && $action === 'list' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        return 'calendar.read';
    }
    return null;
}

function integration_key_auth(): bool
{
    static $authorized = null;
    if ($authorized !== null) { return $authorized; }
    $raw = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($raw === '' && preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) { $raw = trim($m[1]); }
    if ($raw === '') { return $authorized = false; }
    $scope = integration_key_scope();
    if (!$scope || !preg_match('/^dt_([a-f0-9]{16})_([a-f0-9]{64})$/D', $raw, $m)) {
        json_out(['ok' => false, 'error' => 'Invalid API key or unsupported endpoint.'], 401);
    }
    $row = db_one("SELECT setting_value FROM integration_settings WHERE integration = 'api_keys' AND setting_key = ?", [$m[1]]);
    $data = $row ? json_decode($row['setting_value'], true) : null;
    if (!is_array($data) || !hash_equals((string)($data['hash'] ?? ''), hash('sha256', $raw))) {
        json_out(['ok' => false, 'error' => 'Invalid API key.'], 401);
    }
    if (!in_array($scope, $data['scopes'] ?? [], true)) {
        json_out(['ok' => false, 'error' => 'API key does not have the required scope.'], 403);
    }
    if (!rate_limit('integration-key-' . $m[1], 120, 60)) {
        json_out(['ok' => false, 'error' => 'API rate limit exceeded.'], 429);
    }
    return $authorized = true;
}

function integration_key_create(string $label, array $scopes): string
{
    $id = random_token(8);
    $key = 'dt_' . $id . '_' . random_token(32);
    db_exec("INSERT INTO integration_settings (integration, setting_key, setting_value, updated_at) VALUES ('api_keys',?,?,?)", [$id, json_encode(['label' => mb_substr($label, 0, 100), 'hash' => hash('sha256', $key), 'scopes' => $scopes, 'created' => now_utc()]), now_utc()]);
    audit('integration.key.create', 'api_key', $id, implode(', ', $scopes));
    return $key;
}
