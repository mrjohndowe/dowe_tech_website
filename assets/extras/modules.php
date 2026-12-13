<?php
/**
 * Dashboard modules (operations). Each module is a function used by the thin entry files in
 * admin/, employee/, customer/ and webmaster/. Authorization is enforced by dash_start() + per-action checks.
 */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

use_extras('pages', 'service-requests', 'scheduling', 'billing', 'documents', 'crud', 'chat', 'forms');

function tbl(array $head, array $rows, string $id = ''): string
{
    $h = '<div class="table-wrap"><table class="table"' . ($id ? ' id="' . e($id) . '"' : '') . '><thead><tr>';
    foreach ($head as $c) {
        $h .= '<th scope="col">' . e($c) . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr><td>' . implode('</td><td>', $r) . '</td></tr>';
    }
    return $h . ($rows ? '' : '<tr><td colspan="' . count($head) . '" class="empty">Nothing here yet.</td></tr>') . '</tbody></table></div>';
}

function pill_tabs(array $items, string $cur, string $param = 'tab'): string
{
    $h = '<nav class="pill-tabs" aria-label="Filter">';
    foreach ($items as $k => $l) {
        $h .= '<a href="?' . e($param) . '=' . e((string)$k) . '"' . ((string)$k === $cur ? ' class="active" aria-current="page"' : '') . '>' . e($l) . '</a>';
    }
    return $h . '</nav>';
}

function self_redirect(string $query = ''): never
{
    redirect(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . $query, 303);
}

function mod_scope_sql(string $scope): array
{
    if ($scope === 'employee') {
        return ['r.assigned_user_id = ?', [user_id()]];
    }
    if ($scope === 'customer') {
        return ['r.customer_id IN (SELECT id FROM customers WHERE user_id = ?)', [user_id()]];
    }
    return ['1 = 1', []];
}

/* ===================== ADMIN DASHBOARD ===================== */

function mod_admin_dashboard(): void
{
    dash_start('admin', 'Dashboard', 'dashboard.admin');
    $act = "r.status NOT IN ('completed','cancelled')";
    $c = static fn(string $sql, array $p = []): int => (int)db_val($sql, $p);
    $stats = [['Active requests', $c("SELECT COUNT(*) FROM service_requests r WHERE $act"), ''], ['Emergency requests', $c("SELECT COUNT(*) FROM service_requests r WHERE $act AND r.priority = 'emergency'"), 'alert-stat'],
        ['Pending review', $c("SELECT COUNT(*) FROM service_requests WHERE status IN ('new','pending_review')"), ''], ['Completed jobs', $c("SELECT COUNT(*) FROM service_requests WHERE status = 'completed'"), ''],
        ['Upcoming appointments', $c("SELECT COUNT(*) FROM appointments WHERE status <> 'cancelled' AND start_at >= ? AND start_at < ?", [now_utc(), gmdate('Y-m-d H:i:s', time() + 7 * 86400)]), ''],
        ['Open webmaster tickets', $c("SELECT COUNT(*) FROM webmaster_tickets WHERE status IN ('open','in_progress','waiting')"), ''], ['Reviews awaiting moderation', $c("SELECT COUNT(*) FROM website_reviews WHERE status = 'pending'"), ''],
        ['Live chats waiting', $c("SELECT COUNT(*) FROM live_chat_sessions WHERE status IN ('waiting','offline_message')"), '']];
    if (can('finance.view')) {
        $out = (int)db_val("SELECT COALESCE(SUM(total_cents - paid_cents),0) FROM invoices WHERE status <> 'void' AND payment_status <> 'paid'");
        $mon = (int)db_val('SELECT COALESCE(SUM(amount_cents),0) FROM payments WHERE paid_at >= ?', [gmdate('Y-m-01 00:00:00')]);
        $stats[] = ['Revenue this month', money($mon), ''];
        $stats[] = ['Outstanding invoices', money($out), $out > 0 ? 'alert-stat' : ''];
    }
    echo '<div class="stat-grid">';
    foreach ($stats as [$l, $v, $cls]) {
        echo '<div class="stat ' . $cls . '"><span class="v">' . e((string)$v) . '</span><span class="l">' . e($l) . '</span></div>';
    }
    echo '</div><div class="panel-grid">';
    if (can('finance.view')) {
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[gmdate('Y-m', strtotime("-$i months"))] = 0;
        }
        foreach (db_all('SELECT paid_at, amount_cents FROM payments WHERE paid_at >= ?', [gmdate('Y-m-01', strtotime('-5 months'))]) as $p) {
            $k = substr((string)$p['paid_at'], 0, 7);
            if (isset($months[$k])) {
                $months[$k] += (int)$p['amount_cents'];
            }
        }
        $max = max(1, max($months));
        echo '<section class="panel"><h2>Revenue - last 6 months</h2><div class="chart-wrap"><div class="bar-chart" role="img" aria-label="Revenue by month">';
        foreach ($months as $m => $v) {
            echo '<div class="bar" style="height:' . max(2, (int)round($v / $max * 100)) . '%"><b>' . e(money($v)) . '</b><span>' . e(date('M', strtotime($m . '-01'))) . '</span></div>';
        }
        echo '</div></div></section>';
    }
    $by = db_all('SELECT status, COUNT(*) AS n FROM service_requests GROUP BY status');
    echo '<section class="panel"><h2>Requests by status</h2>' . tbl(['Status', 'Count'], array_map(static fn($r) => [status_badge($r['status']), (int)$r['n']], $by)) . '</section>';
    echo '<section class="panel"><h2>Recent requests <a class="btn btn-sm btn-outline" href="requests.php">All</a></h2>' . tbl(['#', 'Customer', 'Service', 'Status'], array_map(static fn($r) => ['<a href="requests.php?id=' . (int)$r['id'] . '">' . e($r['tracking_number']) . '</a>' . ($r['priority'] === 'emergency' ? ' 🚨' : ''), e($r['customer_name']), e(str_limit((string)$r['service_label'], 30)), status_badge($r['status'])],
        db_all('SELECT * FROM service_requests ORDER BY id DESC LIMIT 6'))) . '</section>';
    echo '<section class="panel"><h2>Upcoming appointments</h2>' . tbl(['When', 'Title', 'Status'], array_map(static fn($a) => [e(fmt_dt($a['start_at'])), e(str_limit($a['title'], 36)), status_badge($a['status'])],
        db_all("SELECT * FROM appointments WHERE status <> 'cancelled' AND start_at >= ? ORDER BY start_at LIMIT 6", [now_utc()]))) . '</section>';
    echo '<section class="panel"><h2>Employee availability</h2>' . tbl(['Employee', 'Status'], array_map(static fn($e) => [e($e['display_name']), status_badge($e['availability_status'] === 'available' ? 'online' : 'away')], employees_list())) . '</section>';
    $rv = reviews_summaryx();
    echo '<section class="panel"><h2>Reviews</h2><p>' . $rv . '</p></section>';
    if (can('install.status') || can('server.diagnostics')) {
        $ev = installation_evidence();
        $last = db_one("SELECT backup_ok.created_at, backup_ok.status FROM database_backups backup_ok ORDER BY backup_ok.id DESC LIMIT 1");
        echo '<section class="panel"><h2>System status</h2><table class="table kv"><tbody><tr><th>Application version</th><td>v' . e(app_version()) . '</td></tr><tr><th>Installation</th><td>' . ok_badge($ev['state'] === 'installed', 'Installed', e($ev['state'])) . '</td></tr>'
            . '<tr><th>Configuration lock</th><td>' . ok_badge($ev['lock_valid'], 'Locked', 'Problem') . '</td></tr><tr><th>Database</th><td>' . e(strtoupper(db_driver())) . ' ' . ok_badge(db_integrity(db()) === [], 'Healthy', 'Check') . '</td></tr>'
            . '<tr><th>Last backup</th><td>' . ($last ? e(fmt_dt($last['created_at'])) . ' ' . status_badge($last['status']) : '<span class="badge badge-warning">No backup yet</span>') . '</td></tr>'
            . '<tr><th>PHP</th><td>' . e(PHP_VERSION) . ' ' . ok_badge(version_compare(PHP_VERSION, '8.2.0', '>='), 'Compatible', 'Upgrade') . '</td></tr>'
            . '<tr><th>XAMPP configuration</th><td>' . ok_badge(xampp_validate((string)cfg('XAMPP_PATH'), (string)cfg('XAMPP_DOCUMENT_ROOT'))['ok'], 'Valid format', 'Invalid') . '</td></tr>'
            . '<tr><th>Security alerts (7 days)</th><td>' . (int)db_val("SELECT COUNT(*) FROM installation_events WHERE severity <> 'info' AND created_at >= ?", [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]) . ' installation · '
            . (int)db_val('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND created_at >= ?', [gmdate('Y-m-d H:i:s', time() - 86400)]) . ' failed sign-ins (24h)</td></tr></tbody></table></section>';
    }
    echo '</div>';
    dash_end();
}

function reviews_summaryx(): string
{
    $r = db_one("SELECT COUNT(*) AS n, AVG(rating) AS a FROM website_reviews WHERE status = 'approved'");
    return $r && (int)$r['n'] ? stars_html((int)round((float)$r['a'])) . ' ' . round((float)$r['a'], 1) . ' average across ' . (int)$r['n'] . ' published reviews' : 'No published reviews yet.';
}

/* ===================== REQUESTS (admin / employee / customer) ===================== */

function mod_requests(string $scope): void
{
    $perm = ['admin' => 'requests.view', 'employee' => 'jobs.own', 'customer' => 'customer.portal'][$scope];
    $u = dash_start($scope, $scope === 'customer' ? 'My service requests' : ($scope === 'employee' ? 'My assignments' : 'Service requests'), $perm);
    [$where, $wp] = mod_scope_sql($scope);
    $id = query_int('id');
    $req = $id ? db_one("SELECT r.* FROM service_requests r WHERE r.id = ? AND $where", array_merge([$id], $wp)) : null;
    if ($id && !$req) {
        flash('error', 'Request not found.');
        self_redirect();
    }
    if ($req && is_post()) {
        mod_request_post($scope, $req);
    }
    if (!$req) {
        $tab = query('tab', 'active');
        $cond = ['active' => "r.status NOT IN ('completed','cancelled')", 'emergency' => "r.priority = 'emergency' AND r.status NOT IN ('completed','cancelled')", 'unassigned' => 'r.assigned_user_id IS NULL AND r.status <> \'cancelled\'', 'completed' => "r.status = 'completed'", 'all' => '1 = 1'][$tab] ?? '1 = 1';
        $q = query('q');
        $rows = db_all("SELECT r.* FROM service_requests r WHERE $where AND $cond" . ($q !== '' ? ' AND (r.tracking_number LIKE ? OR r.customer_name LIKE ? OR r.email LIKE ?)' : '') . ' ORDER BY r.priority = \'emergency\' DESC, r.id DESC LIMIT 200', array_merge($wp, $q !== '' ? ['%' . $q . '%', '%' . $q . '%', '%' . $q . '%'] : []));
        echo pill_tabs(['active' => 'Active', 'emergency' => 'Emergency', 'unassigned' => 'Unassigned', 'completed' => 'Completed', 'all' => 'All'], $tab) . '<form class="search-bar" method="get"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="search" name="q" value="' . e($q) . '" placeholder="Search number, name, email" aria-label="Search requests"><button class="btn btn-outline" type="submit">Search</button></form>';
        echo tbl(['Tracking #', 'Customer', 'Service', 'Priority', 'Status', 'Assigned', 'Created'], array_map(static fn($r) => ['<a href="?id=' . (int)$r['id'] . '">' . e($r['tracking_number']) . '</a>', e($r['customer_name']), e(str_limit((string)$r['service_label'], 34)),
            $r['priority'] === 'emergency' ? '<span class="badge badge-warning">⚡ Emergency</span>' : 'Scheduled', status_badge($r['status']), $r['assigned_user_id'] ? e((string)db_val('SELECT display_name FROM users WHERE id = ?', [$r['assigned_user_id']])) : '<span class="muted">—</span>', e(fmt_dt($r['created_at'], 'M j'))], $rows));
        dash_end();
        return;
    }
    $rid = (int)$req['id'];
    echo '<p><a href="?">← All requests</a></p><div class="detail-grid"><div class="stack">';
    echo '<div class="card"><h2>' . e($req['tracking_number']) . ' ' . status_badge($req['status']) . ($req['priority'] === 'emergency' ? ' <span class="badge badge-warning">⚡ Emergency</span>' : '') . '</h2><p><strong>' . e($req['service_label']) . '</strong></p><p class="pre-line">' . e($req['description']) . '</p>';
    echo kv_table(array_filter(['Customer' => $req['customer_name'], 'Email' => $req['email'], 'Phone' => phone_display((string)$req['phone']), 'Preferred contact' => $req['contact_method'], 'Address' => (string)$req['service_address'], 'Device' => (string)$req['device_type'], 'Platform' => (string)$req['os_platform'],
        'Backup status' => (string)$req['backup_status'], 'Remote consent' => (bool)$req['remote_consent'], 'Preferred time' => $req['preferred_at'] ? fmt_dt($req['preferred_at']) : '', 'Instructions' => (string)$req['instructions'],
        'Website budget (approved cap)' => $req['website_budget_cents'] !== null ? money((int)$req['website_budget_cents']) : '', 'Website purpose' => (string)$req['website_purpose'], 'Features' => (string)$req['website_features'], 'Domain/hosting' => (string)$req['domain_hosting'], 'Timeline' => (string)$req['desired_timeline'], 'Budget priorities' => (string)$req['budget_priorities']], static fn($v) => $v !== '' && $v !== null));
    if ($scope !== 'customer') {
        echo '<div class="btn-row">' . ($req['phone'] && phone_e164((string)$req['phone']) ? '<a class="btn btn-sm btn-outline" href="tel:' . e(phone_e164((string)$req['phone'])) . '">📞 Call customer</a>' : '') . '<a class="btn btn-sm btn-outline" href="mailto:' . e($req['email']) . '">✉ Email</a>'
            . ($req['service_address'] ? '<a class="btn btn-sm btn-outline" target="_blank" rel="noopener noreferrer" href="https://www.google.com/maps/dir/?api=1&amp;destination=' . e(rawurlencode((string)$req['service_address'])) . '">🧭 Navigate</a>' : '') . '</div>';
    }
    echo '</div>';
    $atts = request_attachments($rid);
    if ($atts) {
        echo '<div class="card"><h3>Photos & attachments</h3><div class="btn-row">';
        foreach ($atts as $a) {
            echo '<a href="' . e(url('file?id=' . (int)$a['id'])) . '" target="_blank" rel="noopener"><img src="' . e(url('file?id=' . (int)$a['id'])) . '" alt="' . e($a['original_name']) . '" width="120" loading="lazy"></a>';
        }
        echo '</div></div>';
    }
    echo '<div class="card"><h3>Timeline</h3><ul class="timeline">';
    foreach (db_all('SELECT h.*, u.display_name FROM service_request_history h LEFT JOIN users u ON u.id = h.user_id WHERE request_id = ? ORDER BY h.id DESC', [$rid]) as $h) {
        echo '<li><strong>' . e(request_statuses()[$h['status']] ?? $h['status']) . '</strong> <span class="muted small">' . e(fmt_dt($h['created_at'])) . ($h['display_name'] ? ' · ' . e($h['display_name']) : '') . '</span>' . ($h['note'] ? '<br>' . e($h['note']) : '') . '</li>';
    }
    echo '</ul></div><div class="card"><h3>Messages with the customer</h3>' . conv_thread_html(conv_for_request($req), $scope === 'customer' ? 'customer' : 'staff')
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="message">' . field('body', 'Message', '', ['type' => 'textarea', 'rows' => 3, 'required' => true]) . '<button class="btn btn-primary" type="submit">Send</button></form></div></div><div class="stack">';
    if ($scope !== 'customer') {
        echo '<div class="card"><h3>Update status</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="status">' . field('status', 'Status', $req['status'], ['type' => 'select', 'options' => request_statuses()]) . field('note', 'Note (shown on the timeline)', '', ['type' => 'textarea', 'rows' => 2]) . '<button class="btn btn-primary" type="submit">Update</button></form>';
        if ($scope === 'employee') {
            echo '<div class="btn-row big-actions">';
            foreach (['en_route' => '🚗 En route', 'arrived' => '📍 Arrived', 'in_progress' => '🔧 Start work', 'completed' => '✅ Complete'] as $s => $l) {
                echo '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="status"><input type="hidden" name="status" value="' . $s . '"><button class="btn btn-outline" type="submit">' . $l . '</button></form>';
            }
            echo '</div>';
        }
        echo '</div>';
        if (can('dispatch.manage')) {
            $opts = ['' => '— choose employee —'];
            foreach (employees_list() as $e) {
                $opts[$e['id']] = $e['display_name'] . ' (' . ($e['availability_status'] ?? '') . ')';
            }
            echo '<div class="card"><h3>Dispatch</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="assign">' . field('employee_id', $req['assigned_user_id'] ? 'Reassign to' : 'Assign to', (string)$req['assigned_user_id'], ['type' => 'select', 'options' => $opts]) . '<button class="btn btn-primary" type="submit">' . ($req['assigned_user_id'] ? 'Reassign' : 'Assign') . '</button></form></div>';
        }
        echo '<div class="card"><h3>Billing & scheduling</h3><ul class="plain">';
        $base = $scope === 'admin' ? '' : '../' . $scope . '/';
        echo '<li><a href="' . e(url(($scope === 'admin' ? 'admin' : 'employee') . '/estimates.php?request=' . $rid)) . '">Create / view estimates</a></li><li><a href="' . e(url(($scope === 'admin' ? 'admin' : 'employee') . '/invoices.php?request=' . $rid)) . '">Create / view invoices</a></li>';
        if ($scope === 'employee') {
            echo '<li><a href="' . e(url('employee/authorization.php?request=' . $rid)) . '">Record customer authorization</a></li>';
        }
        echo '<li><a href="' . e(url($scope === 'admin' ? 'admin/appointments.php?request=' . $rid : 'employee/appointments.php')) . '">Appointments</a></li></ul></div>';
        $auth = db_one('SELECT * FROM service_authorizations WHERE request_id = ?', [$rid]);
        echo '<div class="card"><h3>Authorization</h3>' . ($auth && (int)$auth['verified'] ? '<p>' . ok_badge(true, 'Verified') . ' ' . e((string)$auth['method']) . ' · ' . e(fmt_dt($auth['verified_at'])) . '</p>' : '<p>' . ok_badge(false, '', 'Not yet verified') . '</p>') . '</div>';
        if ($scope === 'employee') {
            echo '<div class="card"><h3>Before / after photos</h3><form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="photo">' . field('photo', 'Photo', '', ['type' => 'file', 'required' => true, 'attrs' => ' accept="image/*" capture="environment"']) . field('kind', 'Type', 'before', ['type' => 'select', 'options' => ['before' => 'Before', 'after' => 'After']])
                . '<button class="btn btn-outline" type="submit">Upload</button></form></div><div class="card"><h3>Customer signature</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="signature"><canvas id="sig-pad" class="sig-pad" width="480" height="160" aria-label="Signature area"></canvas><input type="hidden" name="signature_data" id="sig-data">'
                . field('signer', 'Printed name', '', ['required' => true]) . '<div class="btn-row"><button class="btn btn-primary" type="submit">Save signature</button><button class="btn btn-outline" type="button" id="sig-clear">Clear</button></div></form></div>';
        }
    } else {
        echo '<div class="card"><h3>Status</h3><p><strong>' . e(request_statuses()[$req['status']] ?? $req['status']) . '</strong></p>' . ($req['assigned_user_id'] ? '<p>Technician: ' . e((string)db_val('SELECT display_name FROM users WHERE id = ?', [$req['assigned_user_id']])) . '</p>' : '<p class="muted">A technician will be assigned soon.</p>') . '</div>';
        foreach (db_all("SELECT * FROM estimates WHERE request_id = ? AND status <> 'draft' ORDER BY id DESC", [$rid]) as $es) {
            echo '<div class="card"><h3>Estimate ' . e($es['number']) . ' ' . status_badge($es['status']) . '</h3><p>' . e(money((int)$es['total_cents'])) . ' · <a href="' . e(url('document?type=estimate&id=' . (int)$es['id'])) . '">View</a></p>' . ($es['status'] === 'sent' ? '<form method="post">' . csrf_field() . '<input type="hidden" name="estimate_id" value="' . (int)$es['id'] . '">' . field('signature', 'Type your full name to approve', '', []) . '<button class="btn btn-primary" name="action" value="approve" type="submit">Approve</button> <button class="btn btn-outline" name="action" value="reject" type="submit" data-confirm="Reject this estimate?">Reject</button></form>' : '') . '</div>';
        }
        echo '<div class="card"><h3>Leave a review</h3><p><a class="btn btn-outline" href="' . e(url('write-review?ref=' . rawurlencode($req['tracking_number']))) . '">Review this service</a></p></div>';
    }
    echo '</div></div>';
    dash_end($scope === 'employee' ? ['employee'] : []);
}

function mod_request_post(string $scope, array $req): void
{
    $rid = (int)$req['id'];
    $a = post('action');
    if ($a === 'message' && post('body') !== '') {
        $cid = conv_for_request($req);
        conv_post($cid, $scope === 'customer' ? 'customer' : 'staff', user_id(), post('body'));
        if ($scope === 'customer') {
            notify_permission(['requests.manage', 'dispatch.manage'], 'new_message', 'Customer message: ' . $req['tracking_number'], str_limit(post('body'), 100), 'admin/requests.php?id=' . $rid);
            if ($req['assigned_user_id']) {
                notify_user((int)$req['assigned_user_id'], 'new_message', 'Customer message: ' . $req['tracking_number'], str_limit(post('body'), 100), 'employee/assignments.php?id=' . $rid);
            }
        } else {
            $cu = db_val('SELECT user_id FROM customers WHERE id = ?', [$req['customer_id']]);
            if ($cu) {
                notify_user((int)$cu, 'new_message', 'New message on ' . $req['tracking_number'], str_limit(post('body'), 100), 'customer/requests.php?id=' . $rid);
            }
            mail_send((string)$req['email'], 'New message about request ' . $req['tracking_number'], post('body') . "\n\nReply: " . abs_url('track-request'));
        }
        flash('success', 'Message sent.');
    } elseif ($scope !== 'customer' && $a === 'status') {
        request_status_set($rid, post('status'), post('note'), user_id()) ? flash('success', 'Status updated.') : flash('warning', 'No change made.');
    } elseif ($scope === 'admin' && $a === 'assign' && can('dispatch.manage')) {
        request_assign($rid, post_int('employee_id'), user_id()) ? flash('success', 'Employee assigned.') : flash('error', 'Choose an active employee.');
    } elseif ($scope === 'employee' && $a === 'photo') {
        $f = uploaded_files('photo')[0] ?? null;
        $up = $f ? secure_upload($f, 'service-photos') : ['ok' => false, 'error' => 'Choose a photo.'];
        if ($up['ok']) {
            db_exec('INSERT INTO attachments (owner_type, owner_id, path, original_name, mime_type, size_bytes, uploaded_by, created_at) VALUES (?,?,?,?,?,?,?,?)', ['service_request', $rid, $up['path'], post('kind', 'before') . '-' . $up['orig'], $up['mime'], $up['size'], user_id(), now_utc()]);
            request_history_add($rid, $req['status'], ucfirst(post('kind', 'before')) . ' photo uploaded', user_id());
        }
        $up['ok'] ? flash('success', 'Photo uploaded.') : flash('error', $up['error']);
    } elseif ($scope === 'employee' && $a === 'signature' && preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', (string)($_POST['signature_data'] ?? ''), $m) && post('signer') !== '') {
        $png = base64_decode($m[1], true);
        if ($png !== false && strlen($png) < 400000 && @getimagesizefromstring($png) !== false) {
            $name = bin2hex(random_bytes(16)) . '.png';
            fs_ensure_dir(app_path('uploads/signatures'), 0750);
            file_put_contents(app_path('uploads/signatures/' . $name), $png);
            db_exec('INSERT INTO attachments (owner_type, owner_id, path, original_name, mime_type, size_bytes, uploaded_by, created_at) VALUES (?,?,?,?,?,?,?,?)', ['service_request', $rid, 'signatures/' . $name, 'signature-' . mb_substr(post('signer'), 0, 60) . '.png', 'image/png', strlen($png), user_id(), now_utc()]);
            request_history_add($rid, $req['status'], 'Customer signature captured (' . mb_substr(post('signer'), 0, 60) . ')', user_id());
            flash('success', 'Signature saved.');
        } else {
            flash('error', 'Draw a signature first.');
        }
    } elseif ($scope === 'customer' && in_array($a, ['approve', 'reject'], true)) {
        $est = db_one("SELECT * FROM estimates WHERE id = ? AND request_id = ? AND status = 'sent'", [post_int('estimate_id'), $rid]);
        if ($est && ($a === 'reject' || mb_strlen(post('signature')) >= 3)) {
            $st = $a === 'approve' ? 'approved' : 'rejected';
            db_exec('UPDATE estimates SET status = ?, signature_name = ?, signed_at = ?, responded_at = ?, updated_at = ? WHERE id = ?', [$st, $st === 'approved' ? post('signature') : null, $st === 'approved' ? now_utc() : null, now_utc(), now_utc(), $est['id']]);
            if ($st === 'approved') {
                request_status_set($rid, 'quote_accepted', 'Estimate ' . $est['number'] . ' approved', null);
            }
            notify_permission(['estimates.manage', 'requests.manage'], 'estimate_' . $st, 'Estimate ' . $st . ': ' . $est['number'], $req['customer_name'], 'admin/requests.php?id=' . $rid, 'high');
            flash('success', 'Estimate ' . $st . '.');
        } else {
            flash('error', 'Type your full name to approve.');
        }
    }
    self_redirect('?id=' . $rid);
}

/* ===================== DISPATCH ===================== */

function mod_dispatch(): void
{
    dash_start('admin', 'Dispatch', 'dispatch.manage');
    if (is_post() && post('action') === 'assign') {
        request_assign(post_int('request_id'), post_int('employee_id'), user_id()) ? flash('success', 'Assigned.') : flash('error', 'Choose an active employee.');
        self_redirect();
    }
    $emps = employees_list();
    $opts = ['' => '— employee —'];
    foreach ($emps as $e) {
        $opts[$e['id']] = $e['display_name'];
    }
    echo '<h2>Unassigned requests</h2>';
    $rows = [];
    foreach (db_all("SELECT * FROM service_requests WHERE assigned_user_id IS NULL AND status NOT IN ('completed','cancelled') ORDER BY priority = 'emergency' DESC, id") as $r) {
        $rows[] = [($r['priority'] === 'emergency' ? '<span class="badge badge-warning">⚡ Emergency</span> ' : '') . '<a href="requests.php?id=' . (int)$r['id'] . '">' . e($r['tracking_number']) . '</a>', e($r['customer_name']), e(str_limit((string)$r['service_label'], 30)), status_badge($r['status']),
            '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="assign"><input type="hidden" name="request_id" value="' . (int)$r['id'] . '">' . field('employee_id', 'Employee', '', ['type' => 'select', 'options' => $opts, 'attrs' => ' aria-label="Employee"']) . '<button class="btn btn-sm btn-primary" type="submit">Assign</button></form>'];
    }
    echo tbl(['Request', 'Customer', 'Service', 'Status', 'Dispatch'], $rows) . '<h2>Employees and their jobs</h2><div class="kanban">';
    foreach ($emps as $e) {
        echo '<section class="panel"><h3>' . e($e['display_name']) . ' ' . status_badge(($e['availability_status'] ?? '') === 'available' ? 'online' : 'away') . '</h3>';
        $jobs = db_all("SELECT * FROM service_requests WHERE assigned_user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY id DESC", [$e['id']]);
        foreach ($jobs as $j) {
            echo '<div class="job ' . ($j['priority'] === 'emergency' ? 'emergency' : '') . '"><h4><a href="requests.php?id=' . (int)$j['id'] . '">' . e($j['tracking_number']) . '</a></h4><p class="small">' . e($j['customer_name']) . ' · ' . e(str_limit((string)$j['service_label'], 28)) . '</p>' . status_badge($j['status']) . '</div>';
        }
        echo $jobs ? '' : '<p class="muted small">No active jobs.</p>';
        echo '</section>';
    }
    echo '</div>';
    dash_end();
}

/* ===================== APPOINTMENTS ===================== */

function mod_appointments(string $scope): void
{
    $perm = ['admin' => 'appointments.manage', 'employee' => 'jobs.own', 'customer' => 'customer.portal'][$scope];
    dash_start($scope, 'Appointments', $perm);
    $where = ['admin' => '1 = 1', 'employee' => 'a.user_id = ' . user_id(), 'customer' => 'a.customer_id IN (SELECT id FROM customers WHERE user_id = ' . user_id() . ')'][$scope];
    if (is_post()) {
        $id = post_int('id');
        $a = $id ? db_one("SELECT a.* FROM appointments a WHERE a.id = ? AND $where", [$id]) : null;
        $act = post('action');
        if ($scope === 'admin' && $act === 'create') {
            $r = appointment_create(['title' => post('title'), 'customer_id' => post_int('customer_id') ?: null, 'request_id' => post_int('request_id') ?: null, 'user_id' => post_int('user_id') ?: null, 'start_local' => post('start'), 'minutes' => post_int('minutes', 60), 'status' => 'confirmed', 'notes' => post('notes')], user_id());
            $r['ok'] ? flash('success', 'Appointment created.') : flash('error', $r['error']);
        } elseif ($a && in_array($act, ['confirmed', 'cancelled', 'completed'], true) && ($scope !== 'customer' || $act === 'cancelled')) {
            appointment_set_status($id, $act, user_id());
            flash('success', 'Appointment ' . $act . '.');
        } elseif ($a && $act === 'reschedule') {
            $r = appointment_reschedule($id, post('start'), user_id());
            $r['ok'] ? flash('success', 'Appointment rescheduled.') : flash('error', $r['error']);
        } elseif ($a && $scope === 'admin' && $act === 'assign') {
            $uid = post_int('user_id');
            if ($uid && !employee_for_assignment($uid)) {
                flash('error', 'Choose an active employee.');
            } elseif ($uid && appointment_overlap($uid, $a['start_at'], $a['end_at'], $id)) {
                flash('error', 'That employee already has an appointment at this time.');
            } else {
                db_exec('UPDATE appointments SET user_id = ?, updated_at = ? WHERE id = ?', [$uid ?: null, now_utc(), $id]);
                appointment_history($id, 'assigned', 'Employee ' . $uid, user_id());
                flash('success', 'Assigned.');
            }
        }
        self_redirect();
    }
    $m = preg_match('/^\d{4}-\d{2}$/', query('m')) ? query('m') : date('Y-m');
    [$y, $mo] = array_map('intval', explode('-', $m));
    $from = local_to_utc($m . '-01 00:00') ?? '1970-01-01';
    $to = local_to_utc(date('Y-m-d', strtotime($m . '-01 +1 month +7 days')) . ' 00:00') ?? '2100-01-01';
    $events = db_all("SELECT a.* FROM appointments a WHERE $where AND a.start_at >= ? AND a.start_at < ? ORDER BY a.start_at", [gmdate('Y-m-d H:i:s', strtotime($from . ' UTC') - 7 * 86400), $to]);
    echo '<div class="toolbar"><div class="btn-row"><a class="btn btn-outline btn-sm" href="?m=' . e(date('Y-m', strtotime($m . '-01 -1 month'))) . '">← Prev</a><strong>' . e(date('F Y', strtotime($m . '-01'))) . '</strong><a class="btn btn-outline btn-sm" href="?m=' . e(date('Y-m', strtotime($m . '-01 +1 month'))) . '">Next →</a></div></div>';
    echo calendar_month_html($y, $mo, $events, '#appt');
    echo '<h2 id="appt">Appointments</h2>';
    $emps = ['' => '— unassigned —'];
    foreach (employees_list() as $e) {
        $emps[$e['id']] = $e['display_name'];
    }
    $rows = [];
    foreach (db_all("SELECT a.* FROM appointments a WHERE $where AND a.status <> 'completed' ORDER BY a.start_at DESC LIMIT 60") as $a) {
        $act = '<form method="post" class="table-actions">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$a['id'] . '">';
        if ($scope !== 'customer' && $a['status'] !== 'confirmed') {
            $act .= '<button class="btn btn-sm btn-primary" name="action" value="confirmed" type="submit">Confirm</button>';
        }
        if ($scope !== 'customer') {
            $act .= '<button class="btn btn-sm btn-outline" name="action" value="completed" type="submit">Complete</button>';
        }
        if ($a['status'] !== 'cancelled') {
            $act .= '<button class="btn btn-sm btn-danger" name="action" value="cancelled" type="submit" data-confirm="Cancel this appointment?">Cancel</button>';
        }
        $act .= '</form><form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$a['id'] . '"><input type="hidden" name="action" value="reschedule"><input type="datetime-local" name="start" value="' . e(utc_to_local_input($a['start_at'])) . '" aria-label="New time" required><button class="btn btn-sm btn-outline" type="submit">Reschedule</button></form>';
        if ($scope === 'admin') {
            $act .= '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$a['id'] . '"><input type="hidden" name="action" value="assign">' . field('user_id', 'Employee', (string)$a['user_id'], ['type' => 'select', 'options' => $emps, 'attrs' => ' aria-label="Employee"']) . '<button class="btn btn-sm btn-outline" type="submit">Assign</button></form>';
        }
        $rows[] = [e(fmt_dt($a['start_at'])), e($a['title']), $a['user_id'] ? e((string)db_val('SELECT display_name FROM users WHERE id = ?', [$a['user_id']])) : '<span class="muted">—</span>', status_badge($a['status']), $act];
    }
    echo tbl(['When', 'Title', 'Employee', 'Status', 'Actions'], $rows);
    if ($scope === 'admin') {
        $cust = ['' => '— none —'];
        foreach (db_all('SELECT id, name FROM customers ORDER BY name LIMIT 300') as $c) {
            $cust[$c['id']] = $c['name'];
        }
        echo '<form method="post" class="card"><h2>New appointment</h2>' . csrf_field() . '<input type="hidden" name="action" value="create"><div class="grid-2">' . field('title', 'Title', '', ['required' => true]) . field('start', 'Start', '', ['type' => 'datetime-local', 'required' => true])
            . field('minutes', 'Duration (minutes)', '60', ['type' => 'number', 'min' => 15]) . field('user_id', 'Employee', '', ['type' => 'select', 'options' => $emps]) . field('customer_id', 'Customer', '', ['type' => 'select', 'options' => $cust])
            . field('request_id', 'Request ID (optional)', (string)query_int('request'), ['type' => 'number']) . '</div>' . field('notes', 'Notes', '', ['type' => 'textarea', 'rows' => 2]) . '<button class="btn btn-primary" type="submit">Create (confirmed)</button></form>';
    }
    dash_end();
}

/* ===================== EMPLOYEES (admin) ===================== */

function mod_employees(): void
{
    dash_start('admin', 'Employees', 'employees.manage');
    $cats = array_column(db_all('SELECT id, name FROM service_categories ORDER BY sort_order'), 'name', 'id');
    if (is_post()) {
        $a = post('action');
        if ($a === 'create') {
            try {
                $pdo = db();
                $pdo->beginTransaction();
                $uid = account_create($pdo, ['username' => post('username'), 'email' => post('email'), 'display_name' => post('display_name'), 'password' => (string)($_POST['password'] ?? ''), 'phone' => post('phone') ?: null, 'sms' => post('sms') ?: null], [post('role') === 'dispatcher' ? 'dispatcher' : 'employee']);
                $eid = pdo_insert($pdo, 'INSERT INTO employees (user_id, job_title, public_phone, public_sms, public_email, show_profile, allow_messages, chat_enabled, created_at, updated_at) VALUES (?,?,?,?,?,1,1,0,?,?)', [$uid, post('job_title') ?: 'Technician', post('phone') ?: null, post('sms') ?: null, post('email'), now_utc(), now_utc()]);
                foreach ((array)($_POST['cats'] ?? []) as $cid) {
                    if (isset($cats[(int)$cid])) {
                        pdo_exec($pdo, 'INSERT INTO employee_services (employee_id, category_id) VALUES (?,?)', [$eid, (int)$cid]);
                    }
                }
                $pdo->commit();
                audit('employee.create', 'user', $uid);
                flash('success', 'Employee account created.');
            } catch (InvalidArgumentException $e) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                flash('error', $e->getMessage());
            }
        } elseif ($a === 'update') {
            $uid = post_int('user_id');
            db_exec('UPDATE users SET status = ?, updated_at = ? WHERE id = ? AND id <> ?', [in_array(post('status'), ['active', 'suspended'], true) ? post('status') : 'active', now_utc(), $uid, user_id()]);
            db_exec('UPDATE employees SET job_title = ?, show_profile = ?, show_phone = ?, show_email = ?, show_sms = ?, allow_messages = ?, assigned_only = ?, chat_enabled = ?, chat_max = ?, chat_departments = ?, contact_restricted_until = ?, updated_at = ? WHERE user_id = ?',
                [post('job_title'), post_bool('show_profile'), post_bool('show_phone'), post_bool('show_email'), post_bool('show_sms'), post_bool('allow_messages'), post_bool('assigned_only'), post_bool('chat_enabled'), max(1, min(20, post_int('chat_max', 3))),
                    implode(',', array_intersect((array)($_POST['deps'] ?? []), array_keys(chat_departments()))) ?: null, post('restricted_until') ? local_to_utc(post('restricted_until') . ' 23:59') : null, now_utc(), $uid]);
            audit('employee.update', 'user', $uid);
            flash('success', 'Employee updated.');
        }
        self_redirect();
    }
    $edit = query_int('edit');
    if ($edit) {
        $e = db_one('SELECT e.*, u.display_name, u.status, u.username, u.email FROM employees e JOIN users u ON u.id = e.user_id WHERE e.user_id = ?', [$edit]);
        if ($e) {
            echo '<form method="post" class="card" style="max-width:760px">' . csrf_field() . '<input type="hidden" name="action" value="update"><input type="hidden" name="user_id" value="' . $edit . '"><h2>' . e($e['display_name']) . '</h2><div class="grid-2">'
                . field('job_title', 'Job title', (string)$e['job_title']) . field('status', 'Account status', $e['status'], ['type' => 'select', 'options' => ['active' => 'Active', 'suspended' => 'Suspended']]) . '</div>';
            foreach (['show_profile' => 'Public profile', 'show_phone' => 'Show phone publicly', 'show_email' => 'Show email publicly', 'show_sms' => 'Offer SMS contact', 'allow_messages' => 'Allow internal messages', 'assigned_only' => 'Only assigned customers may contact', 'chat_enabled' => 'Live chat agent'] as $k => $l) {
                echo field($k, $l, (int)$e[$k], ['type' => 'checkbox']);
            }
            echo '<div class="grid-2">' . field('chat_max', 'Max simultaneous chats', (string)$e['chat_max'], ['type' => 'number', 'min' => 1]) . field('restricted_until', 'Contact restricted until (date)', $e['contact_restricted_until'] ? fmt_dt($e['contact_restricted_until'], 'Y-m-d') : '', ['type' => 'date']) . '</div><fieldset class="field"><legend>Chat departments (none = all)</legend>';
            $deps = array_filter(explode(',', (string)$e['chat_departments']));
            foreach (chat_departments() as $k => $l) {
                echo '<label class="check"><input type="checkbox" name="deps[]" value="' . e($k) . '"' . (in_array($k, $deps, true) ? ' checked' : '') . '> <span>' . e($l) . '</span></label>';
            }
            echo '</fieldset><div class="btn-row"><button class="btn btn-primary" type="submit">Save</button><a class="btn btn-outline" href="employees.php">Cancel</a></div></form>';
            dash_end();
            return;
        }
    }
    $rows = [];
    foreach (db_all("SELECT e.*, u.display_name, u.username, u.email, u.status FROM employees e JOIN users u ON u.id = e.user_id ORDER BY u.display_name") as $e) {
        $rows[] = [e($e['display_name']), e($e['username']), e((string)$e['job_title']), status_badge($e['status']), $e['show_profile'] ? 'Public' : 'Hidden', $e['chat_enabled'] ? status_badge($e['chat_status']) : '—', '<a class="btn btn-sm btn-outline" href="?edit=' . (int)$e['user_id'] . '">Edit</a>'];
    }
    echo tbl(['Name', 'Username', 'Title', 'Account', 'Profile', 'Chat', ''], $rows);
    echo '<form method="post" class="card" style="max-width:760px"><h2>Add employee</h2>' . csrf_field() . '<input type="hidden" name="action" value="create"><div class="grid-2">' . field('display_name', 'Name', '', ['required' => true]) . field('username', 'Username', '', ['required' => true])
        . field('email', 'Email', '', ['type' => 'email', 'required' => true]) . field('password', 'Initial password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'attrs' => ' data-strength']) . field('job_title', 'Job title', 'Technician') . field('role', 'Role', 'employee', ['type' => 'select', 'options' => ['employee' => 'Employee', 'dispatcher' => 'Dispatcher']])
        . field('phone', 'Phone', '', ['type' => 'tel']) . field('sms', 'SMS', '', ['type' => 'tel']) . '</div><fieldset class="field"><legend>Service categories</legend>';
    foreach ($cats as $id => $n) {
        echo '<label class="check"><input type="checkbox" name="cats[]" value="' . (int)$id . '" checked> <span>' . e($n) . '</span></label>';
    }
    echo '</fieldset><button class="btn btn-primary" type="submit">Create account</button></form>';
    dash_end();
}

/* ===================== EMPLOYEE AREA ===================== */

function mod_employee_dashboard(): void
{
    dash_start('employee', 'Dashboard', 'jobs.own');
    $me = user_id();
    $act = (int)db_val("SELECT COUNT(*) FROM service_requests WHERE assigned_user_id = ? AND status NOT IN ('completed','cancelled')", [$me]);
    $today = (int)db_val("SELECT COUNT(*) FROM appointments WHERE user_id = ? AND status <> 'cancelled' AND start_at >= ? AND start_at < ?", [$me, gmdate('Y-m-d 00:00:00'), gmdate('Y-m-d 00:00:00', time() + 86400 * 2)]);
    echo '<div class="stat-grid"><div class="stat"><span class="v">' . $act . '</span><span class="l">Active jobs</span></div><div class="stat"><span class="v">' . $today . '</span><span class="l">Appointments (next 48h)</span></div><div class="stat"><span class="v">' . notifications_unread($me) . '</span><span class="l">Unread notifications</span></div></div>';
    echo '<h2>My jobs</h2>';
    foreach (db_all("SELECT * FROM service_requests WHERE assigned_user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY priority = 'emergency' DESC, id DESC LIMIT 20", [$me]) as $r) {
        echo '<article class="job-card"><strong><a href="assignments.php?id=' . (int)$r['id'] . '">' . e($r['tracking_number']) . '</a> ' . status_badge($r['status']) . ($r['priority'] === 'emergency' ? ' <span class="badge badge-warning">⚡ Emergency</span>' : '') . '</strong><span>' . e($r['customer_name']) . ' · ' . e(str_limit((string)$r['service_label'], 40)) . '</span>'
            . '<div class="btn-row">' . (phone_e164((string)$r['phone']) ? '<a class="btn btn-sm btn-outline" href="tel:' . e(phone_e164((string)$r['phone'])) . '">📞 Call</a>' : '') . ($r['service_address'] ? '<a class="btn btn-sm btn-outline" target="_blank" rel="noopener noreferrer" href="https://www.google.com/maps/dir/?api=1&amp;destination=' . e(rawurlencode((string)$r['service_address'])) . '">🧭 Navigate</a>' : '') . '<a class="btn btn-sm btn-primary" href="assignments.php?id=' . (int)$r['id'] . '">Open</a></div></article>';
    }
    echo $act ? '' : '<p class="empty">No active jobs assigned to you.</p>';
    echo '<h2>Upcoming appointments</h2>' . tbl(['When', 'Title', 'Status'], array_map(static fn($a) => [e(fmt_dt($a['start_at'])), e($a['title']), status_badge($a['status'])], db_all("SELECT * FROM appointments WHERE user_id = ? AND status <> 'cancelled' AND start_at >= ? ORDER BY start_at LIMIT 8", [$me, now_utc()])));
    dash_end();
}

function mod_employee_customers(): void
{
    dash_start('employee', 'Customers', 'jobs.own');
    $rows = [];
    foreach (db_all('SELECT DISTINCT c.* FROM customers c JOIN service_requests r ON r.customer_id = c.id WHERE r.assigned_user_id = ? ORDER BY c.name', [user_id()]) as $c) {
        $rows[] = [e($c['name']), phone_e164((string)$c['phone']) ? '<a href="tel:' . e(phone_e164((string)$c['phone'])) . '">' . e(phone_display((string)$c['phone'])) . '</a>' : '—', '<a href="mailto:' . e($c['email']) . '">' . e($c['email']) . '</a>', e((string)$c['address'])];
    }
    echo '<p class="muted">Customers from jobs assigned to you. Private details of other customers are not shown.</p>' . tbl(['Name', 'Phone', 'Email', 'Address'], $rows);
    dash_end();
}

function mod_messages(): void
{
    if (!function_exists('agent_response_bootstrap') && !defined('DOWE_AGENT_RESPONSES_LOADED')) {
        define('DOWE_AGENT_RESPONSES_LOADED', true);
        require_once __DIR__ . '/agent-responses.php';
    }
    dash_start('employee', 'Messages & live chat', 'jobs.own');
    $me = user_id();
    if (query_int('transcript') && can('chat.agent')) {
        $s = db_one('SELECT * FROM live_chat_sessions WHERE id = ?', [query_int('transcript')]);
        if ($s && chat_agent_can($s)) {
            echo '<div class="card"><h2>Chat transcript - ' . e($s['guest_name']) . '</h2><p class="muted">' . e(fmt_dt($s['created_at'])) . ' · ' . e($s['department']) . '</p>';
            foreach (db_all('SELECT * FROM live_chat_messages WHERE session_id = ? ORDER BY id', [$s['id']]) as $m) {
                echo '<p><strong>' . e($m['sender_type']) . '</strong> <span class="muted small">' . e(fmt_dt($m['created_at'])) . '</span><br>' . e($m['body']) . '</p>';
            }
            echo '<button class="btn btn-outline no-print" data-print type="button">Print / save as PDF</button></div>';
            dash_end(['messaging']);
            return;
        }
    }
    if (is_post() && post('action') === 'reply') {
        $c = db_one('SELECT * FROM conversations WHERE id = ? AND (employee_user_id = ? OR employee_user_id IS NULL OR ? = 1)', [post_int('conversation_id'), $me, can('settings.manage') ? 1 : 0]);
        if ($c && post('body') !== '') {
            conv_post((int)$c['id'], 'staff', $me, post('body'));
            if ($c['customer_user_id']) {
                notify_user((int)$c['customer_user_id'], 'new_message', 'Reply from ' . current_user()['display_name'], str_limit(post('body'), 100), 'customer/messages.php?c=' . $c['id']);
            }
            if ($c['guest_email']) {
                mail_send((string)$c['guest_email'], 'Reply from ' . company_name(), post('body'));
            }
            flash('success', 'Reply sent.');
        }
        self_redirect('?c=' . post_int('conversation_id'));
    }
    $cid = query_int('c');
    if ($cid && ($c = db_one('SELECT * FROM conversations WHERE id = ? AND (employee_user_id = ? OR ? = 1)', [$cid, $me, can('settings.manage') ? 1 : 0]))) {
        db_exec("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND sender_type = 'customer'", [$cid]);
        echo '<p><a href="?">← All conversations</a></p><div class="card"><h2>' . e($c['subject']) . '</h2><p class="muted">' . e((string)($c['guest_name'] ?: 'Customer')) . ' · ' . e((string)$c['guest_email']) . '</p>' . conv_thread_html($cid, 'staff')
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="reply"><input type="hidden" name="conversation_id" value="' . $cid . '">' . field('body', 'Reply', '', ['type' => 'textarea', 'rows' => 3, 'required' => true]) . '<button class="btn btn-primary" type="submit">Send reply</button></form></div>';
    } else {
        $rows = [];
        foreach (db_all("SELECT c.*, (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id AND m.sender_type = 'customer' AND m.is_read = 0) AS unread FROM conversations c WHERE c.kind <> 'request' AND (c.employee_user_id = ? OR ? = 1) ORDER BY c.updated_at DESC LIMIT 60", [$me, can('settings.manage') ? 1 : 0]) as $c) {
            $rows[] = ['<a href="?c=' . (int)$c['id'] . '">' . e($c['subject']) . '</a>', e((string)$c['guest_name']), $c['unread'] ? '<span class="badge badge-warning">' . (int)$c['unread'] . ' new</span>' : '—', e(fmt_dt($c['updated_at']))];
        }
        echo '<h2>Conversations</h2>' . tbl(['Subject', 'From', 'Unread', 'Updated'], $rows);
    }
    if (can('chat.agent')) {
        $emp = chat_my_employee();
        agent_response_bootstrap();
        echo '<h2>Live agent chat</h2>' . (!$emp || !$emp['chat_enabled'] ? '<p class="alert alert-info">You are not enabled as a chat agent. An administrator can enable it on your employee record.</p>' : '')
            . '<section id="agent-console" class="card" data-api="' . e(url('api/messages.php')) . '"><div class="toolbar"><label>Status <select data-agent-status aria-label="Your chat status"><option value="online">Online</option><option value="away">Away</option><option value="offline">Offline</option></select></label></div>'
            . '<div class="grid-3"><div><h3>Open chats</h3><ul class="plain" data-sessions></ul></div>'
            . '<div class="arc" data-agent-response-center data-api="' . e(url('api/agent-responses.php')) . '"><h3>Interactive Agent Response Center</h3>'
            . '<div class="arc-toolbar"><input type="search" class="arc-search" placeholder="Search responses…" aria-label="Search responses"></div>'
            . '<div class="arc-scroll" data-arc-list></div><div data-arc-side></div></div>'
            . '<div><p data-info class="muted">Select a chat.</p><div class="chat-body" data-messages style="height:300px;border:1px solid var(--border-color);border-radius:8px"></div>'
            . '<form data-reply class="inline-form" style="margin-top:.5rem"><div class="field" style="flex:1"><label class="sr-only" for="reply">Reply</label><input id="reply" type="text" maxlength="1000" autocomplete="off" placeholder="Reply…"></div><button class="btn btn-primary btn-sm" type="submit">Send</button></form>'
            . '<div class="btn-row"><button class="btn btn-sm btn-primary" data-act="agent_accept" type="button">Accept</button><button class="btn btn-sm btn-outline" data-act="agent_transfer" type="button">Transfer</button><button class="btn btn-sm btn-outline" data-act="agent_note" type="button">Internal note</button><button class="btn btn-sm btn-outline" data-act="agent_close" type="button">Close</button><button class="btn btn-sm btn-danger" data-act="agent_block" type="button">Block/report</button></div></div>'
            . '</div></section>';
    }
    dash_end(['messaging']);
}

function mod_availability(): void
{
    dash_start('employee', 'Availability', 'jobs.own');
    $me = user_id();
    if (is_post()) {
        db_exec('DELETE FROM employee_availability WHERE user_id = ?', [$me]);
        foreach (range(0, 6) as $d) {
            if (!empty($_POST['on'][$d]) && preg_match('/^\d\d:\d\d$/', (string)($_POST['from'][$d] ?? '')) && preg_match('/^\d\d:\d\d$/', (string)($_POST['to'][$d] ?? '')) && $_POST['from'][$d] < $_POST['to'][$d]) {
                db_exec('INSERT INTO employee_availability (user_id, day_of_week, start_time, end_time, is_available) VALUES (?,?,?,?,1)', [$me, $d, $_POST['from'][$d], $_POST['to'][$d]]);
            }
        }
        db_exec('UPDATE employees SET availability_status = ?, updated_at = ? WHERE user_id = ?', [in_array(post('status'), ['available', 'busy', 'off'], true) ? post('status') : 'available', now_utc(), $me]);
        flash('success', 'Availability saved.');
        self_redirect();
    }
    $cur = [];
    foreach (db_all('SELECT * FROM employee_availability WHERE user_id = ?', [$me]) as $a) {
        $cur[(int)$a['day_of_week']] = $a;
    }
    $emp = db_one('SELECT * FROM employees WHERE user_id = ?', [$me]);
    echo '<form method="post" class="card">' . csrf_field() . field('status', 'Current status', $emp['availability_status'] ?? 'available', ['type' => 'select', 'options' => ['available' => 'Available', 'busy' => 'Busy', 'off' => 'Off duty']]) . '<div class="table-wrap"><table class="table"><thead><tr><th>Day</th><th>Available</th><th>From</th><th>To</th></tr></thead><tbody>';
    foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $d => $n) {
        echo '<tr><th scope="row">' . $n . '</th><td><input type="checkbox" name="on[' . $d . ']" value="1" aria-label="' . $n . ' available"' . (isset($cur[$d]) ? ' checked' : '') . '></td><td><input type="time" name="from[' . $d . ']" value="' . e($cur[$d]['start_time'] ?? '09:00') . '" aria-label="' . $n . ' from"></td><td><input type="time" name="to[' . $d . ']" value="' . e($cur[$d]['end_time'] ?? '17:00') . '" aria-label="' . $n . ' to"></td></tr>';
    }
    echo '</tbody></table></div><button class="btn btn-primary" type="submit">Save availability</button></form>';
    dash_end();
}

function mod_authorization(): void
{
    dash_start('employee', 'Customer authorization', 'jobs.own');
    $me = user_id();
    $rid = query_int('request') ?: post_int('request_id');
    $req = $rid ? db_one('SELECT * FROM service_requests WHERE id = ? AND assigned_user_id = ?', [$rid, $me]) : null;
    if ($req && is_post()) {
        $v = post_bool('verified');
        $row = ['verified' => $v, 'method' => post('method') ?: null, 'verified_at' => $v ? now_utc() : null, 'verified_by' => $v ? $me : null, 'acknowledgment' => post_bool('acknowledgment'), 'access_scope' => post('access_scope') ?: null, 'backup_ack' => post_bool('backup_ack'), 'remote_consent' => post_bool('remote_consent'), 'notes' => post('notes') ?: null, 'updated_at' => now_utc()];
        $ex = db_one('SELECT id FROM service_authorizations WHERE request_id = ?', [$rid]);
        $ex ? db_update_row('service_authorizations', (int)$ex['id'], $row) : db_insert_row('service_authorizations', $row + ['request_id' => $rid]);
        request_history_add($rid, $req['status'], 'Authorization ' . ($v ? 'verified' : 'recorded'), $me);
        audit('authorization.record', 'service_request', $rid);
        flash('success', 'Authorization recorded.');
        self_redirect('?request=' . $rid);
    }
    if (!$req) {
        echo '<p>Select one of your jobs:</p>' . tbl(['Request', 'Customer', ''], array_map(static fn($r) => [e($r['tracking_number']), e($r['customer_name']), '<a class="btn btn-sm btn-primary" href="?request=' . (int)$r['id'] . '">Record authorization</a>'], db_all("SELECT * FROM service_requests WHERE assigned_user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY id DESC", [$me])));
        dash_end();
        return;
    }
    $a = db_one('SELECT * FROM service_authorizations WHERE request_id = ?', [$rid]) ?? [];
    echo '<form method="post" class="card" style="max-width:720px"><h2>' . e($req['tracking_number']) . ' - ' . e($req['customer_name']) . '</h2>' . csrf_field() . '<input type="hidden" name="request_id" value="' . $rid . '">'
        . field('verified', 'Authorization verified', (int)($a['verified'] ?? 0), ['type' => 'checkbox']) . field('method', 'Verification method (e.g. in person, phone call, signed approval)', (string)($a['method'] ?? ''))
        . field('access_scope', 'Device / account access scope', (string)($a['access_scope'] ?? ''), ['type' => 'textarea', 'rows' => 2]) . field('acknowledgment', 'Customer acknowledged the work and its scope', (int)($a['acknowledgment'] ?? 0), ['type' => 'checkbox'])
        . field('backup_ack', 'Customer acknowledged backup / data-loss risk', (int)($a['backup_ack'] ?? 0), ['type' => 'checkbox']) . field('remote_consent', 'Remote-session consent given', (int)($a['remote_consent'] ?? $req['remote_consent']), ['type' => 'checkbox'])
        . field('notes', 'Service notes', (string)($a['notes'] ?? ''), ['type' => 'textarea', 'rows' => 3]) . '<p class="muted small">Do not record passwords, recovery codes or identification document numbers.</p><button class="btn btn-primary" type="submit">Save</button></form>';
    dash_end();
}

function mod_work_history(): void
{
    dash_start('employee', 'Work history', 'jobs.own');
    $rows = array_map(static fn($r) => [e($r['tracking_number']), e($r['customer_name']), e(str_limit((string)$r['service_label'], 36)), e(fmt_dt($r['completed_at'], 'M j, Y'))], db_all("SELECT * FROM service_requests WHERE assigned_user_id = ? AND status = 'completed' ORDER BY completed_at DESC LIMIT 100", [user_id()]));
    echo '<p>' . count($rows) . ' completed job(s) shown.</p>' . tbl(['Request', 'Customer', 'Service', 'Completed'], $rows);
    dash_end();
}

function mod_employee_profile(): void
{
    dash_start('employee', 'My profile', 'jobs.own');
    $me = user_id();
    if (is_post()) {
        $photo = null;
        if ($f = uploaded_files('photo')[0] ?? null) {
            $up = secure_upload($f, 'employees');
            $up['ok'] ? $photo = $up['path'] : flash('error', $up['error']);
        }
        db_exec('UPDATE employees SET job_title = ?, bio = ?, public_phone = ?, public_sms = ?, public_email = ?, show_profile = ?, show_phone = ?, show_email = ?, show_sms = ?, allow_messages = ?, photo = COALESCE(?, photo), updated_at = ? WHERE user_id = ?',
            [post('job_title'), post('bio') ?: null, post('public_phone') ?: null, post('public_sms') ?: null, valid_email(post('public_email')) ? post('public_email') : null, post_bool('show_profile'), post_bool('show_phone'), post_bool('show_email'), post_bool('show_sms'), post_bool('allow_messages'), $photo, now_utc(), $me]);
        flash('success', 'Profile saved.');
        self_redirect();
    }
    $e = db_one('SELECT * FROM employees WHERE user_id = ?', [$me]) ?? [];
    echo '<form method="post" enctype="multipart/form-data" class="card" style="max-width:720px">' . csrf_field() . ($e['photo'] ?? '' ? '<img src="' . e(url('file?employee=' . $me)) . '" alt="Your profile photo" width="96" style="border-radius:50%">' : '') . field('photo', 'Profile photograph', '', ['type' => 'file', 'attrs' => ' accept="image/*"'])
        . '<div class="grid-2">' . field('job_title', 'Job title', (string)($e['job_title'] ?? '')) . field('public_phone', 'Business telephone', (string)($e['public_phone'] ?? ''), ['type' => 'tel']) . field('public_sms', 'Business SMS', (string)($e['public_sms'] ?? ''), ['type' => 'tel']) . field('public_email', 'Business email', (string)($e['public_email'] ?? ''), ['type' => 'email']) . '</div>'
        . field('bio', 'Short bio (public)', (string)($e['bio'] ?? ''), ['type' => 'textarea', 'rows' => 3]);
    foreach (['show_profile' => 'Show my public profile', 'show_phone' => 'Show my phone number', 'show_email' => 'Show my email', 'show_sms' => 'Offer SMS contact', 'allow_messages' => 'Allow website messages'] as $k => $l) {
        echo field($k, $l, (int)($e[$k] ?? 0), ['type' => 'checkbox']);
    }
    echo '<button class="btn btn-primary" type="submit">Save profile</button></form>';
    dash_end();
}

/* ===================== CUSTOMER AREA ===================== */

function mod_customer_dashboard(): void
{
    $u = dash_start('customer', 'Dashboard', 'customer.portal');
    $cw = 'customer_id IN (SELECT id FROM customers WHERE user_id = ' . (int)$u['id'] . ')';
    echo '<div class="stat-grid"><div class="stat"><span class="v">' . (int)db_val("SELECT COUNT(*) FROM service_requests WHERE $cw AND status NOT IN ('completed','cancelled')") . '</span><span class="l">Open requests</span></div>'
        . '<div class="stat"><span class="v">' . (int)db_val("SELECT COUNT(*) FROM estimates WHERE $cw AND status = 'sent'") . '</span><span class="l">Estimates awaiting you</span></div>'
        . '<div class="stat"><span class="v">' . e(money((int)db_val("SELECT COALESCE(SUM(total_cents - paid_cents),0) FROM invoices WHERE $cw AND status <> 'void' AND status <> 'draft' AND payment_status <> 'paid'"))) . '</span><span class="l">Balance due</span></div></div>';
    echo '<div class="btn-row"><a class="btn btn-primary" href="' . e(url('service-request')) . '">New service request</a><a class="btn btn-outline" href="' . e(url('appointments')) . '">Book an appointment</a></div><h2>Recent requests</h2>';
    echo tbl(['Tracking #', 'Service', 'Status'], array_map(static fn($r) => ['<a href="requests.php?id=' . (int)$r['id'] . '">' . e($r['tracking_number']) . '</a>', e((string)$r['service_label']), status_badge($r['status'])], db_all("SELECT * FROM service_requests WHERE $cw ORDER BY id DESC LIMIT 6")));
    dash_end();
}

function mod_customer_docs(string $type): void
{
    dash_start('customer', ucfirst($type) . 's', 'customer.portal');
    $rows = [];
    foreach (db_all('SELECT d.* FROM ' . bill_table($type) . " d WHERE d.status <> 'draft' AND d.customer_id IN (SELECT id FROM customers WHERE user_id = ?) ORDER BY d.id DESC", [user_id()]) as $d) {
        $rows[] = [e($d['number']), e(fmt_dt($d['created_at'], 'M j, Y')), e(money((int)$d['total_cents'])), status_badge($type === 'invoice' ? $d['payment_status'] : $d['status']),
            '<a href="' . e(url('document?type=' . $type . '&id=' . (int)$d['id'])) . '">View / print</a> · <a href="' . e(url('document?type=' . $type . '&format=pdf&id=' . (int)$d['id'])) . '">PDF</a>' . ($type === 'estimate' && $d['status'] === 'sent' && $d['request_id'] ? ' · <a href="requests.php?id=' . (int)$d['request_id'] . '">Respond</a>' : '')];
    }
    echo tbl(['Number', 'Date', 'Total', 'Status', ''], $rows);
    dash_end();
}

function mod_customer_payments(): void
{
    dash_start('customer', 'Payments', 'customer.portal');
    $rows = array_map(static fn($p) => [e($p['receipt_number']), e(fmt_dt($p['paid_at'])), e(money((int)$p['amount_cents'])), e($p['method']), '<a href="' . e(url('document?type=receipt&id=' . (int)$p['id'])) . '">Receipt</a> · <a href="' . e(url('document?type=receipt&format=pdf&id=' . (int)$p['id'])) . '">PDF</a>'],
        db_all('SELECT p.* FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE i.customer_id IN (SELECT id FROM customers WHERE user_id = ?) ORDER BY p.id DESC', [user_id()]));
    echo tbl(['Receipt', 'Date', 'Amount', 'Method', ''], $rows);
    dash_end();
}

function mod_customer_reviews(): void
{
    dash_start('customer', 'My reviews', 'customer.portal');
    echo '<div class="btn-row"><a class="btn btn-primary" href="' . e(url('write-review')) . '">Submit a website review</a><a class="btn btn-outline" href="' . e(url('reviews')) . '">Read all reviews</a></div>';
    echo tbl(['Title', 'Rating', 'Status', 'Date'], array_map(static fn($r) => [e($r['title']), stars_html((int)$r['rating']), status_badge($r['status']), e(fmt_dt($r['created_at'], 'M j, Y'))], db_all('SELECT * FROM website_reviews WHERE user_id = ? ORDER BY id DESC', [user_id()])));
    dash_end();
}

function mod_customer_messages(): void
{
    $u = dash_start('customer', 'Messages', 'customer.portal');
    $uid = (int)$u['id'];
    if (is_post() && post('action') === 'reply') {
        $c = db_one("SELECT * FROM conversations WHERE id = ? AND (customer_user_id = ? OR lower(guest_email) = ?) AND kind <> 'request'", [post_int('conversation_id'), $uid, strtolower($u['email'])]);
        if ($c && post('body') !== '') {
            conv_post((int)$c['id'], 'customer', $uid, post('body'));
            if ($c['employee_user_id']) {
                notify_user((int)$c['employee_user_id'], 'new_message', 'Message from ' . $u['display_name'], str_limit(post('body'), 100), 'employee/messages.php?c=' . $c['id'], 'high');
            }
            flash('success', 'Message sent.');
        }
        self_redirect('?c=' . post_int('conversation_id'));
    }
    $cid = query_int('c');
    $c = $cid ? db_one("SELECT * FROM conversations WHERE id = ? AND (customer_user_id = ? OR lower(guest_email) = ?) AND kind <> 'request'", [$cid, $uid, strtolower($u['email'])]) : null;
    if ($c) {
        db_exec("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND sender_type = 'staff'", [$cid]);
        echo '<p><a href="?">← All messages</a></p><div class="card"><h2>' . e($c['subject']) . '</h2>' . conv_thread_html($cid, 'customer') . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="reply"><input type="hidden" name="conversation_id" value="' . $cid . '">' . field('body', 'Reply', '', ['type' => 'textarea', 'rows' => 3, 'required' => true]) . '<button class="btn btn-primary" type="submit">Send</button></form></div>';
    } else {
        echo '<div class="btn-row"><a class="btn btn-primary" href="' . e(url('contact-employee')) . '">Message an employee</a></div>' . tbl(['Subject', 'Updated', 'Unread'], array_map(static fn($c) => ['<a href="?c=' . (int)$c['id'] . '">' . e($c['subject']) . '</a>', e(fmt_dt($c['updated_at'])), (int)$c['unread'] ? '<span class="badge badge-warning">' . (int)$c['unread'] . ' new</span>' : '—'],
            db_all("SELECT c.*, (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id AND m.sender_type = 'staff' AND m.is_read = 0) AS unread FROM conversations c WHERE c.kind <> 'request' AND (c.customer_user_id = ? OR lower(c.guest_email) = ?) ORDER BY c.updated_at DESC", [$uid, strtolower($u['email'])])));
    }
    dash_end();
}

/** Employee / customer / webmaster "settings" and "profile" pages reuse the shared account settings page. */
function mod_goto_settings(string $anchor = ''): never
{
    require_login();
    redirect(url('settings') . $anchor);
}
