<?php
/** Booking and calendar APIs share the web application's existing records. */
declare(strict_types=1);
require __DIR__ . '/_boot.php';
use_extras('booking');
$action = query('action', defined('DOWE_APPOINTMENT_ACTION') ? DOWE_APPOINTMENT_ACTION : 'slots');
$key = integration_key_auth();
if ($action === 'slots') {
    $emp = query_int('employee') ?: null;
    if ($emp && (!biz_bool('employee_public_profiles_enabled', true) || !db_one("SELECT e.user_id FROM employees e JOIN users u ON u.id=e.user_id WHERE e.user_id=? AND e.show_profile=1 AND u.status='active'", [$emp]))) {
        json_out(['ok' => false, 'error' => 'Unknown technician.'], 404);
    }
    $r = schedule_slots(query('date'), $emp);
    json_out($r + ['timezone' => app_tz()->getName()], $r['ok'] ? 200 : 422);
}
if ($action === 'book') {
    api_require_post();
    $in = json_in();
    $u = $key ? null : current_user();
    if ($u) { $in['email'] = $u['email']; }
    $r = booking_create($in, $u ? (int)$u['id'] : null);
    json_out($r['ok'] ? ['ok' => true, 'appointment_id' => $r['appointment_id'], 'tracking' => $r['tracking'], 'token' => $r['token'], 'status' => $r['status'], 'start' => $r['when'], 'timezone' => app_tz()->getName()] : $r, $r['ok'] ? 201 : 422);
}
if ($action === 'list') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { json_out(['ok' => false, 'error' => 'GET required.'], 405); }
    $where = '1=1'; $params = [];
    if (!$key) {
        require_permission('appointments.manage', 'jobs.own', 'customer.portal');
        if (!can('appointments.manage')) {
            $where = can('jobs.own') ? 'a.user_id = ?' : 'a.customer_id IN (SELECT id FROM customers WHERE user_id = ?)';
            $params[] = user_id();
        }
    }
    $from = query('from', date('Y-m-01'));
    $to = query('to', date('Y-m-t'));
    $parse = static function (string $v): ?DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, app_tz());
        return $d && $d->format('Y-m-d') === $v ? $d : null;
    };
    $f = $parse($from); $t = $parse($to);
    if (!$f || !$t || $t < $f || $f->diff($t)->days > 366) { json_out(['ok' => false, 'error' => 'Use a valid date range of at most 367 days (YYYY-MM-DD).'], 422); }
    $utc = new DateTimeZone('UTC');
    $params[] = $f->setTimezone($utc)->format('Y-m-d H:i:s');
    $params[] = $t->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $rows = db_all("SELECT a.id, a.title, a.start_at, a.end_at, a.status, a.user_id FROM appointments a WHERE $where AND a.end_at > ? AND a.start_at < ? ORDER BY a.start_at LIMIT 1001", $params);
    $truncated = count($rows) > 1000;
    json_out(['ok' => true, 'timezone' => 'UTC', 'range_timezone' => app_tz()->getName(), 'from' => $from, 'to' => $to, 'truncated' => $truncated, 'appointments' => array_slice($rows, 0, 1000)]);
}
json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
