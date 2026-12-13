<?php
/** Shared public appointment booking flow for the website and API. */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function booking_create(array $in, ?int $uid): array
{
    $start = trim((string)($in['start'] ?? ''));
    $employee = (int)($in['employee'] ?? 0) ?: null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $start)) {
        return ['ok' => false, 'errors' => ['start' => 'Choose an available date and time.']];
    }
    if ($employee && (!biz_bool('employee_public_profiles_enabled', true) || !db_one("SELECT e.user_id FROM employees e JOIN users u ON u.id = e.user_id WHERE e.user_id = ? AND e.show_profile = 1 AND u.status = 'active'", [$employee]))) {
        return ['ok' => false, 'errors' => ['employee' => 'Choose an available technician.']];
    }
    if (!empty($in['service_id'])) {
        $svc = db_one('SELECT id, category_id, name FROM services WHERE id = ? AND is_active = 1 AND is_public = 1', [(int)$in['service_id']]);
        if (!$svc) { return ['ok' => false, 'errors' => ['service_id' => 'Choose a public service.']]; }
        $in['category_id'] = $svc['category_id'];
        $in['service_label'] = $svc['name'];
    }
    $in['description'] = 'Appointment request: ' . (trim((string)($in['service_label'] ?? '')) ?: 'service') . '. ' . (string)($in['notes'] ?? '');
    $in['priority'] = 'scheduled';
    $in['preferred_at'] = $start;
    $failure = ['ok' => false, 'errors' => ['start' => 'This time is no longer available.']];
    try {
        $result = db_tx(function () use ($in, $uid, $start, $employee, &$failure) {
            // Serialize public bookings using the business-hours rows, including SQLite writers.
            db_exec('UPDATE business_hours SET day_of_week = day_of_week');
            $slots = schedule_slots(substr($start, 0, 10), $employee);
            if (!in_array($start, array_column($slots['slots'], 'start'), true)) { return $failure; }
            $r = request_create($in, [], $uid, false);
            if (!$r['ok']) { return $r; }
            $req = db_one('SELECT * FROM service_requests WHERE id = ?', [$r['id']]);
            $a = appointment_create(['request_id' => $r['id'], 'customer_id' => $req['customer_id'], 'user_id' => $employee, 'title' => $req['service_label'] . ' - ' . $req['customer_name'], 'start_local' => $start, 'minutes' => 60, 'status' => 'requested', 'notes' => mb_substr((string)($in['notes'] ?? ''), 0, 4000), 'contact_name' => $req['customer_name'], 'contact_email' => $req['email'], 'contact_phone' => $req['phone']], $uid);
            if (!$a['ok']) { $failure['errors']['start'] = $a['error']; throw new DomainException('booking conflict'); }
            return $r + ['appointment_id' => $a['id'], 'when' => $start, 'status' => 'requested'];
        });
    } catch (DomainException $e) { return $failure; }
    if ($result['ok']) {
        $req = db_one('SELECT customer_name, email FROM service_requests WHERE id = ?', [$result['id']]);
        request_receipt($req['customer_name'], $req['email'], $result['tracking'], $result['token']);
    }
    return $result;
}
