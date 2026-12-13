<?php
/** Appointment scheduling: slots from business hours/holidays/employee availability, overlap prevention, calendar rendering. */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function appointment_overlap(int $userId, string $startUtc, string $endUtc, int $ignoreId = 0): bool
{
    return (int)db_val("SELECT COUNT(*) FROM appointments WHERE user_id = ? AND status NOT IN ('cancelled') AND id <> ? AND start_at < ? AND end_at > ?", [$userId, $ignoreId, $endUtc, $startUtc]) > 0;
}

function appointment_slot_capacity_used(string $startUtc, string $endUtc): int
{
    return (int)db_val("SELECT COUNT(*) FROM appointments WHERE status NOT IN ('cancelled') AND start_at < ? AND end_at > ?", [$endUtc, $startUtc]);
}

/** @return array{ok:bool,slots:array,message?:string} */
function schedule_slots(string $date, ?int $employeeId = null, int $minutes = 60): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['ok' => false, 'slots' => [], 'message' => 'Invalid date.'];
    }
    try {
        $day = new DateTimeImmutable($date . ' 00:00:00', app_tz());
    } catch (Throwable) {
        return ['ok' => false, 'slots' => [], 'message' => 'Invalid date.'];
    }
    if ($day->format('Y-m-d') !== $date) { return ['ok' => false, 'slots' => [], 'message' => 'Invalid date.']; }
    if ($day < new DateTimeImmutable('today', app_tz())) {
        return ['ok' => true, 'slots' => [], 'message' => 'That date is in the past.'];
    }
    if ((int)db_val('SELECT COUNT(*) FROM holiday_hours WHERE holiday_date = ? AND is_closed = 1', [$date]) > 0) {
        return ['ok' => true, 'slots' => [], 'message' => 'We are closed on this date (holiday).'];
    }
    $h = db_one('SELECT * FROM business_hours WHERE day_of_week = ?', [(int)$day->format('w')]);
    if (!$h || (int)$h['is_closed']) {
        return ['ok' => true, 'slots' => [], 'message' => 'We are closed on this day. Emergency requests are still accepted online.'];
    }
    if ($employeeId && !employee_for_assignment($employeeId)) {
        return ['ok' => false, 'slots' => [], 'message' => 'Choose an active employee.'];
    }
    $employees = array_map('intval', array_column(employees_list(true, $employeeId ?: null), 'id'));
    $avail = [];
    foreach ($employees as $uid) {
        $a = db_one('SELECT * FROM employee_availability WHERE user_id = ? AND day_of_week = ?', [$uid, (int)$day->format('w')]);
        if ($a && (int)$a['is_available']) {
            $avail[$uid] = $a;
        }
    }
    $slots = [];
    $cur = new DateTimeImmutable($date . ' ' . $h['open_time'], app_tz());
    $close = new DateTimeImmutable($date . ' ' . $h['close_time'], app_tz());
    $earliest = new DateTimeImmutable('+2 hours', app_tz());
    while ($cur->modify('+' . $minutes . ' minutes') <= $close) {
        $end = $cur->modify('+' . $minutes . ' minutes');
        $s = $cur->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $en = $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $free = false;
        if ($cur >= $earliest) {
            if ($avail) {
                $freeCount = 0;
                foreach ($avail as $uid => $a) {
                    if ($cur->format('H:i') >= $a['start_time'] && $end->format('H:i') <= $a['end_time'] && !appointment_overlap($uid, $s, $en)) {
                        $freeCount++;
                    }
                }
                $unassigned = (int)db_val("SELECT COUNT(*) FROM appointments WHERE user_id IS NULL AND status <> 'cancelled' AND start_at < ? AND end_at > ?", [$en, $s]);
                $free = $freeCount > $unassigned;
            } elseif (!$employeeId) {
                $free = appointment_slot_capacity_used($s, $en) < 1;
            }
        }
        if ($free) {
            $slots[] = ['start' => $cur->format('Y-m-d H:i'), 'label' => $cur->format('g:i A')];
        }
        $cur = $end;
    }
    return ['ok' => true, 'slots' => $slots, 'message' => $slots ? '' : 'No times are available on this date. Please choose another day.'];
}

function appointment_history(int $id, string $action, string $detail = '', ?int $uid = null): void
{
    db_exec('INSERT INTO appointment_history (appointment_id, action, detail, user_id, created_at) VALUES (?,?,?,?,?)', [$id, $action, mb_substr($detail, 0, 255) ?: null, $uid, now_utc()]);
}

/** Creates an appointment. Employee double-booking is refused. */
function appointment_create(array $d, ?int $by = null): array
{
    $start = local_to_utc((string)$d['start_local']);
    if ($start === null) {
        return ['ok' => false, 'error' => 'Invalid start time.'];
    }
    $minutes = max(15, min(480, (int)($d['minutes'] ?? 60)));
    $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') + $minutes * 60);
    $uid = !empty($d['user_id']) ? (int)$d['user_id'] : null;
    if ($uid && !employee_for_assignment($uid)) {
        return ['ok' => false, 'error' => 'Choose an active employee.'];
    }
    if ($uid && appointment_overlap($uid, $start, $end)) {
        return ['ok' => false, 'error' => 'That employee already has an appointment during this time.'];
    }
    if (!$uid && appointment_slot_capacity_used($start, $end) >= max(1, count(employees_list()))) {
        return ['ok' => false, 'error' => 'That time slot is no longer available.'];
    }
    $now = now_utc();
    $id = db_insert('INSERT INTO appointments (request_id, customer_id, user_id, title, start_at, end_at, status, notes, contact_name, contact_email, contact_phone, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$d['request_id'] ?? null, $d['customer_id'] ?? null, $uid, mb_substr((string)$d['title'], 0, 190), $start, $end, $d['status'] ?? 'requested', $d['notes'] ?? null, $d['contact_name'] ?? null, $d['contact_email'] ?? null, $d['contact_phone'] ?? null, $by, $now, $now]);
    appointment_history($id, 'created', 'Status ' . ($d['status'] ?? 'requested'), $by);
    if ($uid) {
        notify_user($uid, 'appointment_confirmation', 'Appointment: ' . $d['title'], fmt_dt($start), 'employee/appointments.php');
    }
    notify_permission('appointments.manage', 'appointment_request', 'Appointment ' . ($d['status'] ?? 'requested') . ': ' . $d['title'], fmt_dt($start), 'admin/appointments.php');
    return ['ok' => true, 'id' => $id];
}

function appointment_set_status(int $id, string $status, ?int $uid, string $note = ''): bool
{
    if (!in_array($status, ['requested', 'confirmed', 'rescheduled', 'cancelled', 'completed'], true)) {
        return false;
    }
    $a = db_one('SELECT * FROM appointments WHERE id = ?', [$id]);
    if (!$a) {
        return false;
    }
    db_exec('UPDATE appointments SET status = ?, updated_at = ? WHERE id = ?', [$status, now_utc(), $id]);
    appointment_history($id, $status, $note, $uid);
    $type = ['confirmed' => 'appointment_confirmation', 'cancelled' => 'appointment_cancellation', 'rescheduled' => 'appointment_rescheduling'][$status] ?? 'appointment_update';
    if ($a['contact_email'] && in_array($status, ['confirmed', 'cancelled', 'rescheduled'], true)) {
        mail_send((string)$a['contact_email'], 'Appointment ' . $status . ': ' . $a['title'], 'Your appointment on ' . fmt_dt($a['start_at']) . " is $status.\n$note");
    }
    if ($a['user_id']) {
        notify_user((int)$a['user_id'], $type, 'Appointment ' . $status, $a['title'] . ' · ' . fmt_dt($a['start_at']), 'employee/appointments.php');
    }
    return true;
}

function appointment_reschedule(int $id, string $startLocal, ?int $uid): array
{
    $a = db_one('SELECT * FROM appointments WHERE id = ?', [$id]);
    $start = local_to_utc($startLocal);
    if (!$a || $start === null) {
        return ['ok' => false, 'error' => 'Invalid appointment or time.'];
    }
    $len = strtotime($a['end_at'] . ' UTC') - strtotime($a['start_at'] . ' UTC');
    $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') + $len);
    if ($a['user_id'] && appointment_overlap((int)$a['user_id'], $start, $end, $id)) {
        return ['ok' => false, 'error' => 'The assigned employee is already booked at that time.'];
    }
    db_exec('UPDATE appointments SET start_at = ?, end_at = ?, status = ?, updated_at = ? WHERE id = ?', [$start, $end, 'rescheduled', now_utc(), $id]);
    appointment_history($id, 'rescheduled', 'Moved to ' . fmt_dt($start), $uid);
    appointment_set_status($id, 'rescheduled', $uid, 'New time: ' . fmt_dt($start));
    return ['ok' => true];
}

/** Month calendar (accessible table). $events: list of rows with start_at, title, status, id. */
function calendar_month_html(int $year, int $month, array $events, string $linkBase = ''): string
{
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), app_tz());
    $start = $first->modify('-' . (int)$first->format('w') . ' days');
    $byDay = [];
    foreach ($events as $ev) {
        $byDay[fmt_dt($ev['start_at'], 'Y-m-d')][] = $ev;
    }
    $today = (new DateTimeImmutable('now', app_tz()))->format('Y-m-d');
    $h = '<table class="cal"><caption class="sr-only">' . e($first->format('F Y')) . ' appointments</caption><thead><tr>';
    foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d) {
        $h .= '<th scope="col">' . $d . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    for ($w = 0; $w < 6; $w++) {
        $h .= '<tr>';
        for ($i = 0; $i < 7; $i++) {
            $day = $start->modify('+' . ($w * 7 + $i) . ' days');
            $k = $day->format('Y-m-d');
            $cls = ($day->format('n') != $month ? 'other ' : '') . ($k === $today ? 'today' : '');
            $h .= '<td class="' . trim($cls) . '"><span class="d">' . $day->format('j') . '</span>';
            foreach (array_slice($byDay[$k] ?? [], 0, 3) as $ev) {
                $h .= '<a class="ev ' . e($ev['status']) . '" href="' . e($linkBase . '?id=' . (int)$ev['id']) . '" title="' . e($ev['title'] . ' - ' . $ev['status']) . '">' . e(fmt_dt($ev['start_at'], 'g:ia')) . ' ' . e($ev['title']) . '</a>';
            }
            if (count($byDay[$k] ?? []) > 3) {
                $h .= '<span class="muted">+' . (count($byDay[$k]) - 3) . ' more</span>';
            }
            $h .= '</td>';
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table>';
}
