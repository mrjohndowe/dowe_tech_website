<?php
/** Service requests: creation, tracking, status history, assignment (dispatch). */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function tracking_number(): string
{
    do {
        $n = 'DT-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    } while ((int)db_val('SELECT COUNT(*) FROM service_requests WHERE tracking_number = ?', [$n]) > 0);
    return $n;
}

function customer_upsert(string $name, string $email, string $phone, string $address = '', ?int $userId = null): int
{
    $email = strtolower($email);
    $c = db_one('SELECT id, user_id FROM customers WHERE lower(email) = ? ORDER BY id LIMIT 1', [$email]);
    $now = now_utc();
    if ($c) {
        db_exec('UPDATE customers SET name = ?, phone = ?, updated_at = ?' . ($userId && !$c['user_id'] ? ', user_id = ' . (int)$userId : '') . ' WHERE id = ?', [$name, $phone, $now, $c['id']]);
        return (int)$c['id'];
    }
    return db_insert('INSERT INTO customers (user_id, name, email, phone, address, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', [$userId, $name, $email, $phone, $address ?: null, $now, $now]);
}

function request_history_add(int $id, string $status, string $note = '', ?int $uid = null): void
{
    db_exec('INSERT INTO service_request_history (request_id, status, note, user_id, created_at) VALUES (?,?,?,?,?)', [$id, $status, mb_substr($note, 0, 500) ?: null, $uid, now_utc()]);
}

function request_create(array $in, array $photos, ?int $userId, bool $sendReceipt = true): array
{
    $e = [];
    $d = [];
    foreach (['name' => 160, 'phone' => 40, 'email' => 190, 'address' => 255, 'device' => 120, 'platform' => 120, 'backup' => 60, 'service_label' => 190, 'domain' => 190, 'timeline' => 120, 'audience' => 255] as $k => $max) {
        $d[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
    }
    foreach (['description' => 4000, 'instructions' => 2000, 'purpose' => 2000, 'features' => 2000, 'priorities' => 2000] as $k => $max) {
        $d[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
    }
    if (!empty($in['hp_url'])) {
        return ['ok' => false, 'errors' => ['form' => 'Submission rejected.']];
    }
    if (!rate_limit('request-' . client_ip(), 8, 3600)) {
        return ['ok' => false, 'errors' => ['form' => 'Too many requests from your network. Please call us instead.']];
    }
    if ($d['name'] === '') {
        $e['name'] = 'Your name is required.';
    }
    if (phone_e164($d['phone']) === '') {
        $e['phone'] = 'Enter a valid 10-digit telephone number.';
    }
    if (!valid_email($d['email'])) {
        $e['email'] = 'Enter a valid email address.';
    }
    $method = in_array($in['contact_method'] ?? '', ['email', 'phone', 'sms', 'portal'], true) ? $in['contact_method'] : 'email';
    $cat = db_one('SELECT * FROM service_categories WHERE id = ? AND is_active = 1', [(int)($in['category_id'] ?? 0)]);
    if (!$cat) {
        $e['category_id'] = 'Choose a service category.';
    }
    $serviceId = (int)($in['service_id'] ?? 0);
    $svc = $serviceId ? db_one('SELECT * FROM services WHERE id = ? AND is_active = 1', [$serviceId]) : null;
    if ($svc) {
        $d['service_label'] = $svc['name'];
    } elseif ($d['service_label'] === '') {
        $e['service_id'] = 'Choose or describe the service you need.';
    }
    $priority = ($in['priority'] ?? '') === 'emergency' ? 'emergency' : 'scheduled';
    if (mb_strlen($d['description']) < 10) {
        $e['description'] = 'Please describe the problem (at least 10 characters).';
    }
    $budget = null;
    $isWeb = $cat && $cat['slug'] === 'website-creation';
    if ($isWeb) {
        $budget = to_cents((string)($in['budget'] ?? ''));
        if ($budget <= 0) {
            $e['budget'] = 'Enter your approved website budget - the website is built within it.';
        }
        if ($d['purpose'] === '') {
            $e['purpose'] = 'Tell us the website purpose and target audience.';
        }
    }
    $preferred = null;
    if (!empty($in['preferred_at'])) {
        $preferred = local_to_utc((string)$in['preferred_at']);
    }
    if ($e) {
        return ['ok' => false, 'errors' => $e];
    }
    $uploads = [];
    foreach (array_slice($photos, 0, 4) as $f) {
        $up = secure_upload($f, 'service-requests');
        if (!$up['ok']) {
            return ['ok' => false, 'errors' => ['photos' => $up['error']]];
        }
        $uploads[] = $up;
    }
    $tracking = tracking_number();
    $token = random_token(16);
    $now = now_utc();
    $cid = customer_upsert($d['name'], $d['email'], $d['phone'], $d['address'], $userId);
    $id = db_insert('INSERT INTO service_requests (tracking_number, track_token_hash, customer_id, customer_name, phone, email, contact_method, category_id, service_id, service_label, priority, service_address, remote_consent, description, device_type, os_platform, backup_status, website_purpose, website_audience, website_budget_cents, website_features, domain_hosting, desired_timeline, budget_priorities, preferred_at, instructions, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$tracking, hash('sha256', $token), $cid, $d['name'], $d['phone'], strtolower($d['email']), $method, $cat['id'], $svc['id'] ?? null, $d['service_label'], $priority, $d['address'] ?: null,
            post_bool_arr($in, 'remote_consent'), $d['description'], $d['device'] ?: null, $d['platform'] ?: null, $d['backup'] ?: null, $isWeb ? $d['purpose'] : null, $isWeb ? $d['audience'] : null,
            $budget, $isWeb ? $d['features'] : null, $isWeb ? $d['domain'] : null, $d['timeline'] ?: null, $isWeb ? $d['priorities'] : null, $preferred, $d['instructions'] ?: null, 'new', $now, $now]);
    foreach ($uploads as $u) {
        db_exec('INSERT INTO attachments (owner_type, owner_id, path, original_name, mime_type, size_bytes, uploaded_by, created_at) VALUES (?,?,?,?,?,?,?,?)', ['service_request', $id, $u['path'], $u['orig'], $u['mime'], $u['size'], $userId, $now]);
    }
    request_history_add($id, 'new', 'Request received');
    notify_permission(['requests.manage', 'dispatch.manage'], $priority === 'emergency' ? 'emergency_request' : 'new_request',
        ($priority === 'emergency' ? 'EMERGENCY request ' : 'New request ') . $tracking, $d['name'] . ' - ' . $d['service_label'], 'admin/requests.php?id=' . $id, $priority === 'emergency' ? 'urgent' : 'normal');
    if ($sendReceipt) { request_receipt($d['name'], $d['email'], $tracking, $token); }
    return ['ok' => true, 'id' => $id, 'tracking' => $tracking, 'token' => $token];
}

function request_receipt(string $name, string $email, string $tracking, string $token): void
{
    $url = 'track-request?n=' . rawurlencode($tracking) . '&t=' . $token;
    mail_send($email, 'We received your service request ' . $tracking,
        "Hello $name,\n\nThank you for contacting " . company_name() . ". Your tracking number is $tracking.\nTrack your request securely: " . abs_url($url) . "\n\nWe will contact you using your preferred method.");
}

function post_bool_arr(array $in, string $k): int
{
    return !empty($in[$k]) && $in[$k] !== '0' ? 1 : 0;
}

/** Customer-facing lookup: tracking number AND (secret token OR email on file). */
function request_lookup(string $number, string $token, string $email): ?array
{
    $r = db_one('SELECT * FROM service_requests WHERE tracking_number = ?', [strtoupper(trim($number))]);
    if (!$r) {
        return null;
    }
    if ($token !== '' && hash_equals((string)$r['track_token_hash'], hash('sha256', $token))) {
        return $r;
    }
    if ($email !== '' && hash_equals(strtolower((string)$r['email']), strtolower(trim($email)))) {
        return $r;
    }
    return null;
}

function request_status_set(int $id, string $status, string $note, ?int $uid): bool
{
    if (!isset(request_statuses()[$status])) {
        return false;
    }
    $r = db_one('SELECT * FROM service_requests WHERE id = ?', [$id]);
    if (!$r || $r['status'] === $status) {
        return false;
    }
    $now = now_utc();
    db_exec('UPDATE service_requests SET status = ?, updated_at = ?, completed_at = ? WHERE id = ?', [$status, $now, $status === 'completed' ? $now : $r['completed_at'], $id]);
    request_history_add($id, $status, $note, $uid);
    audit('request.status', 'service_request', $id, $r['status'] . ' -> ' . $status);
    $label = request_statuses()[$status];
    $custUser = db_val('SELECT user_id FROM customers WHERE id = ?', [$r['customer_id']]);
    $type = ['en_route' => 'employee_en_route', 'arrived' => 'employee_arrived', 'completed' => 'service_completed', 'cancelled' => 'request_cancelled'][$status] ?? 'request_status';
    if ($custUser) {
        notify_user((int)$custUser, $type, 'Request ' . $r['tracking_number'] . ': ' . $label, $note, 'customer/requests.php?id=' . $id, in_array($status, ['en_route', 'arrived'], true) ? 'high' : 'normal');
    }
    if (in_array($status, ['en_route', 'arrived', 'completed', 'quote_provided', 'scheduled', 'cancelled'], true)) {
        mail_send((string)$r['email'], 'Update on your request ' . $r['tracking_number'], "Status: $label\n" . ($note !== '' ? "$note\n" : '') . "\nTrack: " . abs_url('track-request'));
    }
    if ($status === 'completed' && biz_bool('reviews_auto_invite', true)) {
        db_exec('INSERT INTO review_invitations (request_id, email, channel, status, created_at) VALUES (?,?,?,?,?)', [$id, $r['email'], 'email', 'sent', $now]);
        mail_send((string)$r['email'], 'How did we do? Share your honest review',
            "Thank you for choosing " . company_name() . ". We would value your honest feedback, whatever your experience:\n" . abs_url('write-review?ref=' . rawurlencode($r['tracking_number'])));
        if ($custUser) {
            notify_user((int)$custUser, 'review_invitation', 'Share your experience', 'Leave an honest review of your recent service.', 'write-review?ref=' . $r['tracking_number']);
        }
    }
    if ($r['assigned_user_id'] && $uid !== (int)$r['assigned_user_id']) {
        notify_user((int)$r['assigned_user_id'], 'request_status', $r['tracking_number'] . ': ' . $label, $note, 'employee/assignments.php?id=' . $id);
    }
    return true;
}

function request_assign(int $id, int $employeeUserId, int $byUserId): bool
{
    $r = db_one('SELECT * FROM service_requests WHERE id = ?', [$id]);
    $emp = employee_for_assignment($employeeUserId);
    if (!$r || !$emp) {
        return false;
    }
    $action = $r['assigned_user_id'] ? 'reassigned' : 'assigned';
    db_exec('UPDATE service_requests SET assigned_user_id = ?, updated_at = ? WHERE id = ?', [$employeeUserId, now_utc(), $id]);
    db_exec('INSERT INTO service_assignments (request_id, user_id, assigned_by, action, created_at) VALUES (?,?,?,?,?)', [$id, $employeeUserId, $byUserId, $action, now_utc()]);
    request_history_add($id, $r['status'], ucfirst($action) . ' to ' . $emp['display_name'], $byUserId);
    if (in_array($r['status'], ['new', 'pending_review', 'quote_accepted', 'scheduled', 'awaiting_customer', 'quote_provided'], true)) {
        request_status_set($id, 'assigned', 'Assigned to ' . $emp['display_name'], $byUserId);
    }
    notify_user($employeeUserId, $action === 'assigned' ? 'employee_assignment' : 'employee_reassignment', ($r['priority'] === 'emergency' ? 'EMERGENCY job ' : 'New job ') . $r['tracking_number'], $r['customer_name'] . ' - ' . $r['service_label'], 'employee/assignments.php?id=' . $id, $r['priority'] === 'emergency' ? 'urgent' : 'high');
    if ($r['assigned_user_id'] && (int)$r['assigned_user_id'] !== $employeeUserId) {
        notify_user((int)$r['assigned_user_id'], 'employee_reassignment', 'Job reassigned: ' . $r['tracking_number'], 'This job was reassigned to another employee.', '', 'normal');
    }
    audit('request.' . $action, 'service_request', $id, 'employee ' . $employeeUserId);
    return true;
}

/** Staff or assigned-employee access check for a request row. */
function request_staff_can(array $r): bool
{
    return can('requests.view') || (can('jobs.own') && (int)$r['assigned_user_id'] === user_id());
}

function request_attachments(int $id): array
{
    return db_all("SELECT * FROM attachments WHERE owner_type = 'service_request' AND owner_id = ? ORDER BY id", [$id]);
}

/** Staff profiles define the employee roster; account roles only authorize access.
 * Keep legacy employee-role accounts selectable even if their profile is missing.
 */
function employees_list(bool $onlyActive = true, ?int $employeeUserId = null): array
{
    $sql = "SELECT u.id, u.display_name, e.job_title, e.availability_status FROM users u LEFT JOIN employees e ON e.user_id = u.id WHERE (e.user_id IS NOT NULL OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = 'employee'))";
    $params = [];
    if ($onlyActive) { $sql .= " AND u.status = 'active'"; }
    if ($employeeUserId !== null) { $sql .= ' AND u.id = ?'; $params[] = $employeeUserId; }
    return db_all($sql . ' ORDER BY u.display_name, u.id', $params);
}

function employee_for_assignment(int $userId): ?array
{
    return $userId > 0 ? (employees_list(true, $userId)[0] ?? null) : null;
}
