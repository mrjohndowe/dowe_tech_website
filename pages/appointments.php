<?php
declare(strict_types=1);
defined('DOWE_BOOT') || exit;
use_extras('pages', 'service-requests', 'scheduling', 'booking');
$errors = [];
$done = null;
$u = current_user();
if (is_post()) {
    $in = $_POST;
    if ($u) { $in['email'] = $u['email']; }
    $result = booking_create($in, $u ? (int)$u['id'] : null);
    if ($result['ok']) { $done = $result; }
    else { $errors = $result['errors']; }
}

site_header(page_meta('Schedule an Appointment', 'Book an on-site or remote appointment online.'));
page_hero('Schedule an appointment', 'Pick a day and an available time. We confirm every appointment.');
echo '<section class="section"><div class="container" style="max-width:860px">';
if ($done) {
    echo '<div class="card next-step"><h2>✔ Appointment requested</h2><p>Requested time: <strong>' . e(fmt_dt(local_to_utc($done['when']) ?? '')) . '</strong>. We will confirm it shortly. Tracking number: <strong>' . e($done['tracking']) . '</strong>.</p><a class="btn btn-primary" href="' . e(url('track-request?n=' . rawurlencode($done['tracking']) . '&t=' . $done['token'])) . '">Track this request</a></div></div></section>';
    site_footer();
    return;
}
echo form_errors_summary($errors) . '<form method="post" class="card" data-validate novalidate>' . csrf_field() . '<div class="hp" aria-hidden="true"><label>Leave empty<input name="hp_url" tabindex="-1" autocomplete="off"></label></div>';
$cats = array_column(db_all('SELECT id, name FROM service_categories WHERE is_active = 1 ORDER BY sort_order'), 'name', 'id');
$emps = ['' => 'Any available technician'];
foreach (db_all("SELECT e.user_id, u.display_name FROM employees e JOIN users u ON u.id = e.user_id WHERE e.show_profile = 1 AND u.status = 'active'") as $e) {
    $emps[$e['user_id']] = $e['display_name'];
}
echo '<div class="grid-2">' . field('name', 'Your name', $_POST['name'] ?? ($u['display_name'] ?? ''), ['required' => true], $errors) . field('phone', 'Telephone', $_POST['phone'] ?? ($u['phone'] ?? ''), ['required' => true, 'type' => 'tel'], $errors)
    . field('email', 'Email', $_POST['email'] ?? ($u['email'] ?? ''), ['required' => true, 'type' => 'email'], $errors)
    . field('category_id', 'Service category', $_POST['category_id'] ?? '', ['type' => 'select', 'required' => true, 'options' => ['' => '— choose —'] + $cats], $errors)
    . field('service_label', 'Service needed', $_POST['service_label'] ?? '', ['required' => true]) . field('employee', 'Technician', $_POST['employee'] ?? '', ['type' => 'select', 'options' => $emps], $errors) . '</div>'
    . field('notes', 'Notes', $_POST['notes'] ?? '', ['type' => 'textarea', 'rows' => 3])
    . '<h2>Choose a time</h2>' . field('appt_date', 'Date', '', ['type' => 'date', 'min' => date('Y-m-d'), 'attrs' => ' data-api="' . e(url('api/appointments.php')) . '"'])
    . '<div id="slot-grid" aria-live="polite"><p class="muted">Select a date to see available times.</p></div><input type="hidden" name="start" id="appt_start">' . (isset($errors['start']) ? '<p class="field-error" role="alert">✖ ' . e($errors['start']) . '</p>' : '')
    . '<script>document.getElementById("f_appt_date").id="appt_date";document.getElementById("f_employee").id="appt_employee";</script><button class="btn btn-primary btn-lg" type="submit">Request appointment</button></form>';
echo '<script src="' . e(asset('js/scheduling.js')) . '" defer></script></div></section>';
site_footer();
