<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
$action = query('action', 'me');
if ($action === 'csrf') { json_out(['ok' => true, 'csrf_token' => csrf_token()]); }
if ($action === 'me') {
    $u = current_user();
    json_out(['ok' => true, 'authenticated' => $u !== null, 'user' => $u ? ['id' => (int)$u['id'], 'name' => $u['display_name'], 'roles' => user_roles((int)$u['id'])] : null]);
}
api_require_post();
if ($action === 'logout') {
    logout_user();
    json_out(['ok' => true]);
}
if ($action === 'login') {
    $in = json_in();
    $r = attempt_login((string)($in['identifier'] ?? ''), (string)($in['password'] ?? ''), (string)($in['code'] ?? ''));
    if (!$r['ok']) {
        json_out(['ok' => false, 'error' => $r['error'], 'need_totp' => !empty($r['need_totp'])], !empty($r['need_totp']) ? 401 : 403);
    }
    json_out(['ok' => true, 'redirect' => role_home(), 'csrf_token' => csrf_token()]);
}
json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
