<?php
/** Dashboard modules (finance, community, site and server administration). */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

use_extras('modules', 'backups', 'updater', 'server-diagnostics', 'reviews');

/* ===================== BILLING ===================== */

function mod_billing(string $type, string $scope): void
{
    $perm = $scope === 'admin' ? ($type === 'invoice' ? 'invoices.manage' : 'estimates.manage') : 'billing.own';
    dash_start($scope, ucfirst($type) . 's', $perm);
    $me = user_id();
    $own = static fn(?int $rid): bool => $scope === 'admin' || ($rid && (int)db_val('SELECT COUNT(*) FROM service_requests WHERE id = ? AND assigned_user_id = ?', [$rid, $me]) > 0);
    $id = query_int('id');
    $doc = $id ? bill_doc($type, $id) : null;
    if ($doc && !$own($doc['request_id'] ? (int)$doc['request_id'] : null)) {
        deny_access();
    }
    if (is_post()) {
        $a = post('action');
        if ($a === 'save') {
            $head = bill_head_from_post();
            if (!$own($head['request_id'] ?: null)) {
                deny_access();
            }
            if ($head['request_id'] && !$head['customer_id']) {
                $head['customer_id'] = (int)db_val('SELECT customer_id FROM service_requests WHERE id = ?', [$head['request_id']]);
            }
            $r = bill_save($type, $id ?: null, $head, bill_items_from_post());
            $r['ok'] ? flash('success', ucfirst($type) . ' saved.') : flash('error', $r['error']);
            self_redirect($r['ok'] ? '?id=' . $r['id'] : ($id ? '?id=' . $id : '?request=' . $head['request_id']));
        } elseif ($doc && $a === 'email') {
            if ($doc['status'] === 'draft') {
                db_exec('UPDATE ' . bill_table($type) . ' SET status = ?, updated_at = ? WHERE id = ?', ['sent', now_utc(), $id]);
            }
            document_email($type, $doc) ? flash('success', 'Emailed to the customer (or logged in the local outbox).') : flash('error', 'No customer email is on file.');
            if ($doc['customer_user_id']) {
                notify_user((int)$doc['customer_user_id'], $type . '_ready', ucfirst($type) . ' ' . $doc['number'], money((int)$doc['total_cents']), 'customer/' . $type . 's.php');
            }
            self_redirect('?id=' . $id);
        } elseif ($doc && $type === 'estimate' && $a === 'to_invoice') {
            $head = ['customer_id' => $doc['customer_id'], 'request_id' => $doc['request_id'], 'status' => 'draft', 'due' => '', 'mobile_fee_cents' => $doc['mobile_fee_cents'], 'emergency_fee_cents' => $doc['emergency_fee_cents'], 'discount_cents' => $doc['discount_cents'], 'tax_bps' => $doc['tax_bps'], 'notes' => $doc['notes'], 'over_budget_approved' => 0];
            $r = bill_save('invoice', null, $head, array_map(static fn($i) => ['kind' => $i['kind'], 'description' => $i['description'], 'quantity' => (float)$i['quantity'], 'unit_cents' => (int)$i['unit_cents'], 'line_cents' => (int)$i['line_cents']], $doc['items']));
            if ($r['ok']) {
                db_exec('UPDATE invoices SET estimate_id = ? WHERE id = ?', [$id, $r['id']]);
                flash('success', 'Invoice created from the estimate.');
                redirect(url(($scope === 'admin' ? 'admin' : 'employee') . '/invoices.php?id=' . $r['id']), 303);
            }
            flash('error', $r['error']);
            self_redirect('?id=' . $id);
        } elseif ($doc && $type === 'invoice' && $a === 'payment') {
            $r = payment_record($id, to_cents(post('amount')), post('method'), post('reference'), post('notes'));
            $r['ok'] ? flash('success', 'Payment recorded. Receipt ' . $r['receipt']) : flash('error', $r['error']);
            self_redirect('?id=' . $id);
        }
    }
    $ctx = bill_editor_context($type);
    if ($doc || isset($_GET['new']) || isset($_GET['request'])) {
        echo '<p><a href="?">← All ' . e($type) . 's</a></p>';
        if ($doc) {
            echo '<div class="toolbar"><div><strong>' . e($doc['number']) . '</strong> ' . status_badge($type === 'invoice' ? $doc['payment_status'] : $doc['status']) . '</div><div class="btn-row"><a class="btn btn-outline btn-sm" href="' . e(url('document?type=' . $type . '&id=' . $id)) . '">View / print</a><a class="btn btn-outline btn-sm" href="' . e(url('document?type=' . $type . '&format=pdf&id=' . $id)) . '">PDF</a>'
                . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="email"><button class="btn btn-sm btn-primary" type="submit">Email to customer</button></form>'
                . ($type === 'estimate' ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="to_invoice"><button class="btn btn-sm btn-outline" type="submit">Create invoice</button></form>' : '') . '</div></div>';
        } else {
            $rid = query_int('request');
            $ctx['request_id'] = $rid ?: null;
            $ctx['customer_id'] = $rid ? (int)db_val('SELECT customer_id FROM service_requests WHERE id = ?', [$rid]) : null;
            if ($scope === 'employee') {
                $ctx['requests'] = [];
                foreach (db_all('SELECT id, tracking_number, customer_name FROM service_requests WHERE assigned_user_id = ? ORDER BY id DESC', [$me]) as $r) {
                    $ctx['requests'][$r['id']] = $r['tracking_number'] . ' - ' . $r['customer_name'];
                }
            }
        }
        echo bill_editor_html($type, $doc, $ctx);
        if ($doc && $type === 'invoice') {
            $pays = db_all('SELECT * FROM payments WHERE invoice_id = ? ORDER BY id', [$id]);
            echo '<div class="card"><h2>Payments</h2>' . tbl(['Receipt', 'Date', 'Amount', 'Method', ''], array_map(static fn($p) => [e($p['receipt_number']), e(fmt_dt($p['paid_at'])), e(money((int)$p['amount_cents'])), e($p['method']), '<a href="' . e(url('document?type=receipt&id=' . (int)$p['id'])) . '">Receipt</a>'], $pays));
            $opts = array_combine(payment_methods(), payment_methods());
            echo '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="payment">' . field('amount', 'Amount ($)', number_format(max(0, (int)$doc['total_cents'] - (int)$doc['paid_cents']) / 100, 2, '.', ''), ['type' => 'number', 'step' => '0.01', 'required' => true]) . field('method', 'Method', 'Cash', ['type' => 'select', 'options' => $opts])
                . field('reference', 'Reference (no card numbers)', '') . '<button class="btn btn-primary" type="submit">Record payment</button></form></div>';
        }
        dash_end(['admin']);
        return;
    }
    $where = $scope === 'admin' ? '1 = 1' : 'd.request_id IN (SELECT id FROM service_requests WHERE assigned_user_id = ' . $me . ')';
    $rows = [];
    foreach (db_all('SELECT d.*, c.name AS cname FROM ' . bill_table($type) . " d LEFT JOIN customers c ON c.id = d.customer_id WHERE $where ORDER BY d.id DESC LIMIT 200") as $d) {
        $rows[] = ['<a href="?id=' . (int)$d['id'] . '">' . e($d['number']) . '</a>', e((string)$d['cname']), e(fmt_dt($d['created_at'], 'M j, Y')), e(money((int)$d['total_cents'])), status_badge($type === 'invoice' ? $d['payment_status'] : $d['status'])];
    }
    echo '<div class="toolbar"><span></span><a class="btn btn-primary" href="?new=1">+ New ' . e($type) . '</a></div>' . tbl(['Number', 'Customer', 'Date', 'Total', 'Status'], $rows);
    dash_end();
}

function mod_payments(): void
{
    dash_start('admin', 'Payments', 'payments.manage');
    if (is_post() && post('action') === 'payment') {
        $r = payment_record(post_int('invoice_id'), to_cents(post('amount')), post('method'), post('reference'), post('notes'));
        $r['ok'] ? flash('success', 'Payment recorded. Receipt ' . $r['receipt']) : flash('error', $r['error']);
        self_redirect();
    }
    $inv = ['' => '— select invoice —'];
    foreach (db_all("SELECT i.id, i.number, i.total_cents, i.paid_cents, c.name FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.status <> 'void' AND i.payment_status <> 'paid' ORDER BY i.id DESC LIMIT 200") as $i) {
        $inv[$i['id']] = $i['number'] . ' - ' . $i['name'] . ' (due ' . money((int)$i['total_cents'] - (int)$i['paid_cents']) . ')';
    }
    echo '<form method="post" class="card inline-form">' . csrf_field() . '<input type="hidden" name="action" value="payment">' . field('invoice_id', 'Invoice', '', ['type' => 'select', 'options' => $inv, 'required' => true]) . field('amount', 'Amount ($)', '', ['type' => 'number', 'step' => '0.01', 'required' => true])
        . field('method', 'Method', 'Cash', ['type' => 'select', 'options' => array_combine(payment_methods(), payment_methods())]) . field('reference', 'Reference', '') . '<button class="btn btn-primary" type="submit">Record payment</button></form>';
    echo tbl(['Receipt', 'Date', 'Invoice', 'Amount', 'Method', ''], array_map(static fn($p) => [e($p['receipt_number']), e(fmt_dt($p['paid_at'])), e($p['number']), e(money((int)$p['amount_cents'])), e($p['method']), '<a href="' . e(url('document?type=receipt&id=' . (int)$p['id'])) . '">Receipt</a>'],
        db_all('SELECT p.*, i.number FROM payments p JOIN invoices i ON i.id = p.invoice_id ORDER BY p.id DESC LIMIT 200')));
    dash_end();
}

/* ===================== REVIEWS & TICKETS ===================== */

function mod_reviews_admin(): void
{
    dash_start('admin', 'Reviews', 'reviews.moderate');
    if (is_post()) {
        $id = post_int('id');
        $a = post('action');
        if (in_array($a, ['approve', 'reject'], true)) {
            db_exec('UPDATE website_reviews SET status = ?, moderated_at = ?, moderated_by = ? WHERE id = ?', [$a === 'approve' ? 'approved' : 'rejected', now_utc(), user_id(), $id]);
        } elseif ($a === 'verify') {
            db_exec('UPDATE website_reviews SET is_verified = 1 - is_verified WHERE id = ?', [$id]);
        } elseif ($a === 'flag') {
            db_exec('UPDATE website_reviews SET is_flagged = 1 - is_flagged, flag_reason = ? WHERE id = ?', ['flagged by staff', $id]);
        } elseif ($a === 'respond' && post('body') !== '') {
            db_exec('INSERT INTO review_responses (review_id, user_id, body, is_published, created_at) VALUES (?,?,?,1,?)', [$id, user_id(), mb_substr(post('body'), 0, 2000), now_utc()]);
        } elseif ($a === 'resolve') {
            db_exec('UPDATE review_reports SET status = ?, resolved_by = ?, resolved_at = ? WHERE id = ?', ['resolved', user_id(), now_utc(), post_int('report_id')]);
        }
        audit('review.' . $a, 'website_review', $id);
        flash('success', 'Done.');
        self_redirect('?tab=' . e(query('tab', 'pending')));
    }
    $tab = query('tab', 'pending');
    echo pill_tabs(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'flagged' => 'Flagged / reported'], $tab);
    $w = ['pending' => "status = 'pending'", 'approved' => "status = 'approved'", 'rejected' => "status = 'rejected'", 'flagged' => 'is_flagged = 1'][$tab] ?? "status = 'pending'";
    foreach (db_all("SELECT * FROM website_reviews WHERE $w ORDER BY id DESC LIMIT 100") as $r) {
        $btn = static fn(string $act, string $label, string $cls = 'btn-outline') => '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm ' . $cls . '" name="action" value="' . $act . '" type="submit">' . $label . '</button></form>';
        echo '<article class="card" style="margin-bottom:1rem"><div class="toolbar"><div>' . stars_html((int)$r['rating']) . ' <strong>' . e($r['title']) . '</strong> ' . status_badge($r['status']) . ($r['is_verified'] ? ' <span class="badge badge-success">✔ Verified</span>' : '') . ($r['is_flagged'] ? ' <span class="badge badge-error">⚑ ' . e((string)$r['flag_reason']) . '</span>' : '') . '</div><span class="muted small">' . e(fmt_dt($r['created_at'])) . '</span></div>'
            . '<p class="pre-line">' . e($r['body']) . '</p><p class="muted small">— ' . e($r['display_name']) . ($r['request_reference'] ? ' · ref ' . e($r['request_reference']) : '') . '</p><div class="btn-row">' . $btn('approve', 'Approve', 'btn-primary') . $btn('reject', 'Reject', 'btn-danger') . $btn('verify', $r['is_verified'] ? 'Remove verified' : 'Mark verified') . $btn('flag', $r['is_flagged'] ? 'Clear flag' : 'Flag') . '</div>';
        foreach (db_all("SELECT * FROM review_reports WHERE review_id = ? AND status = 'open'", [$r['id']]) as $rp) {
            echo '<p class="alert alert-warning"><span>Report: ' . e($rp['reason']) . ' (' . e(fmt_dt($rp['created_at'])) . ')</span></p><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="report_id" value="' . (int)$rp['id'] . '"><button class="btn btn-sm btn-outline" name="action" value="resolve" type="submit">Resolve report</button></form>';
        }
        foreach (db_all('SELECT * FROM review_responses WHERE review_id = ? ORDER BY id', [$r['id']]) as $rs) {
            echo '<div class="biz-reply"><strong>Business response</strong> <span class="muted small">' . e(fmt_dt($rs['created_at'])) . '</span><p class="pre-line">' . e($rs['body']) . '</p></div>';
        }
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="action" value="respond">' . field('body', 'Publish a business response', '', ['type' => 'textarea', 'rows' => 2]) . '<button class="btn btn-sm btn-outline" type="submit">Publish response</button></form></article>';
    }
    dash_end();
}

function mod_tickets(string $area): void
{
    dash_start($area, 'Support tickets', 'tickets.manage');
    $id = query_int('id');
    $t = $id ? db_one('SELECT * FROM webmaster_tickets WHERE id = ?', [$id]) : null;
    if ($t && is_post()) {
        $a = post('action');
        $now = now_utc();
        $me = current_user();
        if ($a === 'reply' && post('body') !== '') {
            $int = post_bool('internal');
            db_exec('INSERT INTO webmaster_ticket_messages (ticket_id, user_id, author_name, body, is_internal, created_at) VALUES (?,?,?,?,?,?)', [$id, $me['id'], $me['display_name'], mb_substr(post('body'), 0, 3000), $int, $now]);
            if (!$int) {
                mail_send((string)$t['email'], 'Update on ticket ' . $t['ticket_number'], post('body') . "\n\nView: " . abs_url('contact-webmaster?n=' . $t['ticket_number']) . ' (use your private link)');
                if ($t['user_id']) {
                    notify_user((int)$t['user_id'], 'ticket_reply', 'Reply on ' . $t['ticket_number'], str_limit(post('body'), 100), 'settings');
                }
            }
        } elseif ($a === 'update') {
            $st = in_array(post('status'), ['open', 'in_progress', 'waiting', 'resolved', 'closed'], true) ? post('status') : $t['status'];
            $pr = in_array(post('priority'), ['low', 'normal', 'high', 'urgent'], true) ? post('priority') : $t['priority'];
            db_exec('UPDATE webmaster_tickets SET status = ?, priority = ?, assigned_to = ?, updated_at = ?, closed_at = ? WHERE id = ?', [$st, $pr, post_int('assigned_to') ?: null, $now, in_array($st, ['resolved', 'closed'], true) ? $now : null, $id]);
            db_exec('INSERT INTO webmaster_ticket_messages (ticket_id, user_id, author_name, body, is_internal, created_at) VALUES (?,?,?,?,1,?)', [$id, $me['id'], $me['display_name'], "Ticket updated: status $st, priority $pr", $now]);
            audit('ticket.update', 'webmaster_ticket', $id, "$st/$pr");
        }
        flash('success', 'Saved.');
        self_redirect('?id=' . $id);
    }
    if ($t) {
        $staff = ['' => '— unassigned —'];
        foreach (db_all("SELECT DISTINCT u.id, u.display_name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id WHERE p.slug = 'tickets.manage' AND u.status = 'active'") as $s) {
            $staff[$s['id']] = $s['display_name'];
        }
        echo '<p><a href="?">← All tickets</a></p><div class="detail-grid"><div class="stack"><div class="card"><h2>' . e($t['ticket_number']) . ' ' . status_badge($t['status']) . ' ' . status_badge($t['priority']) . '</h2><h3>' . e($t['subject']) . '</h3><p class="pre-line">' . e($t['description']) . '</p>'
            . kv_table(array_filter(['From' => $t['name'] . ' <' . $t['email'] . '>', 'Category' => $t['category'], 'Page' => (string)$t['page_url'], 'Browser' => (string)$t['browser_info'], 'OS' => (string)$t['os_info'], 'Theme' => (string)$t['theme_info'], 'Created' => fmt_dt($t['created_at'])], static fn($v) => $v !== '' && $v !== null)) . '</div>';
        foreach (db_all("SELECT * FROM attachments WHERE owner_type = 'webmaster_ticket' AND owner_id = ?", [$id]) as $a) {
            echo '<a href="' . e(url('file?id=' . (int)$a['id'])) . '" target="_blank" rel="noopener"><img src="' . e(url('file?id=' . (int)$a['id'])) . '" alt="Screenshot ' . e($a['original_name']) . '" width="160"></a>';
        }
        echo '<div class="card"><h3>Conversation</h3><div class="thread">';
        foreach (db_all('SELECT * FROM webmaster_ticket_messages WHERE ticket_id = ? ORDER BY id', [$id]) as $m) {
            echo '<div class="msg ' . ($m['user_id'] ? 'me' : '') . '"><strong class="small">' . e($m['author_name']) . ($m['is_internal'] ? ' · INTERNAL NOTE' : '') . '</strong><br>' . e($m['body']) . '<time>' . e(fmt_dt($m['created_at'])) . '</time></div>';
        }
        echo '</div><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="reply">' . field('body', 'Reply or internal note', '', ['type' => 'textarea', 'rows' => 3, 'required' => true]) . field('internal', 'Internal note (not visible to the customer)', 0, ['type' => 'checkbox']) . '<button class="btn btn-primary" type="submit">Post</button></form></div></div>'
            . '<div class="card"><h3>Manage</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="update">' . field('status', 'Status', $t['status'], ['type' => 'select', 'options' => ['open' => 'Open', 'in_progress' => 'In progress', 'waiting' => 'Waiting on customer', 'resolved' => 'Resolved', 'closed' => 'Closed']])
            . field('priority', 'Priority', $t['priority'], ['type' => 'select', 'options' => ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent']]) . field('assigned_to', 'Assigned to', (string)$t['assigned_to'], ['type' => 'select', 'options' => $staff]) . '<button class="btn btn-primary" type="submit">Update</button></form></div></div>';
        dash_end();
        return;
    }
    $tab = query('tab', 'open');
    echo pill_tabs(['open' => 'Open', 'mine' => 'Assigned to me', 'resolved' => 'Resolved / closed', 'all' => 'All'], $tab);
    $w = ['open' => "status IN ('open','in_progress','waiting')", 'mine' => 'assigned_to = ' . user_id(), 'resolved' => "status IN ('resolved','closed')", 'all' => '1 = 1'][$tab] ?? '1 = 1';
    echo tbl(['Ticket', 'Subject', 'From', 'Category', 'Priority', 'Status', 'Updated'], array_map(static fn($r) => ['<a href="?id=' . (int)$r['id'] . '">' . e($r['ticket_number']) . '</a>', e(str_limit($r['subject'], 40)), e($r['name']), e($r['category']), status_badge($r['priority']), status_badge($r['status']), e(fmt_dt($r['updated_at'], 'M j'))],
        db_all("SELECT * FROM webmaster_tickets WHERE $w ORDER BY priority = 'urgent' DESC, id DESC LIMIT 200")));
    dash_end();
}

/* ===================== REPORTS ===================== */

function mod_reports(): void
{
    if (query('export') !== '') {
        require_permission('reports.view');
        $map = ['requests' => 'SELECT tracking_number, customer_name, email, service_label, priority, status, created_at FROM service_requests ORDER BY id', 'invoices' => 'SELECT number, status, payment_status, total_cents, paid_cents, created_at FROM invoices ORDER BY id',
            'payments' => 'SELECT receipt_number, amount_cents, method, paid_at FROM payments ORDER BY id', 'customers' => 'SELECT name, email, phone, created_at FROM customers ORDER BY id'];
        $k = query('export');
        if (!isset($map[$k]) || (in_array($k, ['invoices', 'payments'], true) && !can('finance.view')) || ($k === 'customers' && !can('customers.view'))) {
            deny_access();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $k . '-' . date('Ymd') . '.csv"');
        $rows = db_all($map[$k]);
        echo implode(',', array_map('csv_cell', array_keys($rows[0] ?? ['empty' => '']))) . "\n";
        foreach ($rows as $r) {
            echo implode(',', array_map('csv_cell', $r)) . "\n";
        }
        audit('report.export', 'report', $k);
        exit;
    }
    dash_start('admin', 'Reports', 'reports.view');
    echo '<div class="btn-row"><span>Export CSV:</span>';
    foreach (['requests', 'invoices', 'payments', 'customers'] as $k) {
        echo '<a class="btn btn-sm btn-outline" href="?export=' . $k . '">' . ucfirst($k) . '</a>';
    }
    echo '</div><div class="panel-grid"><section class="panel"><h2>Requests by service category</h2>' . tbl(['Category', 'Requests'], array_map(static fn($r) => [e((string)$r['name']), (int)$r['n']], db_all('SELECT c.name, COUNT(r.id) AS n FROM service_categories c LEFT JOIN service_requests r ON r.category_id = c.id GROUP BY c.id, c.name ORDER BY n DESC'))) . '</section>';
    if (can('finance.view')) {
        $by = [];
        foreach (db_all('SELECT paid_at, amount_cents FROM payments') as $p) {
            $k = substr((string)$p['paid_at'], 0, 7);
            $by[$k] = ($by[$k] ?? 0) + (int)$p['amount_cents'];
        }
        krsort($by);
        echo '<section class="panel"><h2>Revenue by month</h2>' . tbl(['Month', 'Revenue'], array_map(static fn($k, $v) => [e($k), e(money($v))], array_keys($by), $by)) . '</section>';
    }
    echo '<section class="panel"><h2>Employee workload</h2>' . tbl(['Employee', 'Active', 'Completed'], array_map(static fn($e) => [e($e['display_name']), (int)db_val("SELECT COUNT(*) FROM service_requests WHERE assigned_user_id = ? AND status NOT IN ('completed','cancelled')", [$e['id']]), (int)db_val("SELECT COUNT(*) FROM service_requests WHERE assigned_user_id = ? AND status = 'completed'", [$e['id']])], employees_list())) . '</section></div>';
    dash_end();
}

/* ===================== BUSINESS SETTINGS ===================== */

function mod_business_settings(): void
{
    dash_start('admin', 'Business settings', 'business.manage');
    $sections = [
        'Company' => [['company_name', 'Company name'], ['company_address', 'Street address'], ['company_city', 'City'], ['company_state', 'State'], ['company_zip', 'ZIP'], ['company_phone', 'Telephone', 'tel'], ['company_sms', 'SMS number', 'tel'], ['company_email', 'Email', 'email'], ['company_website', 'Website'], ['company_latitude', 'Latitude'], ['company_longitude', 'Longitude'],
            ['company_address_public', 'Show street address publicly', 'bool'], ['emergency_available', 'Emergency service available', 'bool'], ['sms_confirmed', 'Number confirmed for business text messaging (enables Text buttons)', 'bool']],
        'Social links' => [['social_facebook', 'Facebook URL', 'url'], ['social_instagram', 'Instagram URL', 'url'], ['social_linkedin', 'LinkedIn URL', 'url'], ['social_youtube', 'YouTube URL', 'url'], ['social_x', 'X URL', 'url']],
        'Contact' => [['employee_contact_enabled', 'Employee contact enabled', 'bool'], ['employee_messaging_enabled', 'Employee messaging enabled', 'bool'], ['employee_public_profiles_enabled', 'Public employee profiles', 'bool'], ['employee_public_contact_enabled', 'Public employee contact details', 'bool'],
            ['webmaster_name', 'Webmaster name'], ['webmaster_email', 'Webmaster email', 'email'], ['webmaster_phone', 'Webmaster phone', 'tel'], ['webmaster_sms', 'Webmaster SMS', 'tel'], ['webmaster_public', 'Show webmaster contact details publicly', 'bool'], ['webmaster_tickets_enabled', 'Webmaster tickets enabled', 'bool']],
        'Billing' => [['tax_rate_bps', 'Default sales tax (basis points, 825 = 8.25%)', 'number'], ['payment_methods', 'Payment methods (comma separated)'], ['estimate_prefix', 'Estimate number prefix'], ['invoice_prefix', 'Invoice number prefix'], ['invoice_terms', 'Invoice terms', 'area'], ['invoice_footer', 'Invoice footer']],
        'Reviews & chat' => [['reviews_enabled', 'Native reviews enabled', 'bool'], ['reviews_moderation', 'Moderate reviews before publishing', 'bool'], ['reviews_photos', 'Allow review photos', 'bool'], ['reviews_auto_invite', 'Send review invitations after completed jobs', 'bool'], ['chat_enabled', 'Live chat enabled', 'bool'], ['chat_response_text', 'Expected response-time text'], ['chat_timeout_minutes', 'Abandoned chat timeout (minutes)', 'number']],
        'SEO & content' => [['seo_home_title', 'Home page title'], ['seo_home_description', 'Home page description', 'area'], ['about_content', 'About Us content (approved text only)', 'area'], ['website_budget_statement', 'Website Creation budget statement']],
    ];
    foreach (['privacy' => 'Privacy policy', 'terms' => 'Terms of service', 'cancellation' => 'Cancellation policy', 'refund_policy' => 'Refund policy', 'authorization' => 'Service authorization policy', 'accessibility' => 'Accessibility statement'] as $k => $l) {
        $sections['Policies'][] = ['policy_' . $k, $l . ' (text)', 'area'];
        $sections['Policies'][] = ['policy_' . $k . '_approved', 'Approved for publication: ' . $l, 'bool'];
    }
    if (is_post()) {
        $a = post('action');
        if ($a === 'settings') {
            foreach ($sections as $fields) {
                foreach ($fields as $f) {
                    $k = $f[0];
                    $t = $f[2] ?? 'text';
                    $v = $t === 'bool' ? (post_bool($k) ? 'true' : 'false') : post($k);
                    if ($t === 'email' && $v !== '' && !valid_email($v)) {
                        continue;
                    }
                    if ($t === 'url' && $v !== '' && !preg_match('#^https://#', $v)) {
                        continue;
                    }
                    biz_set($k, mb_substr($v, 0, $t === 'area' ? 8000 : 400));
                }
            }
            audit('settings.business', 'business_settings');
            flash('success', 'Business settings saved.');
        } elseif ($a === 'hours') {
            foreach (range(0, 6) as $d) {
                $o = (string)($_POST['open'][$d] ?? '09:00');
                $c = (string)($_POST['close'][$d] ?? '17:00');
                if (preg_match('/^\d\d:\d\d$/', $o) && preg_match('/^\d\d:\d\d$/', $c)) {
                    db_exec('UPDATE business_hours SET is_closed = ?, open_time = ?, close_time = ? WHERE day_of_week = ?', [!empty($_POST['closed'][$d]) ? 1 : 0, $o, $c, $d]);
                }
            }
            flash('success', 'Business hours saved.');
        } elseif ($a === 'holiday_add' && preg_match('/^\d{4}-\d{2}-\d{2}$/', post('date'))) {
            db_exec('INSERT INTO holiday_hours (holiday_date, name, is_closed) VALUES (?,?,1)', [post('date'), mb_substr(post('name') ?: 'Holiday', 0, 120)]);
        } elseif ($a === 'holiday_del') {
            db_exec('DELETE FROM holiday_hours WHERE id = ?', [post_int('id')]);
        }
        self_redirect();
    }
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="settings">';
    foreach ($sections as $title => $fields) {
        echo '<details class="details" id="' . e(strtolower(strtok($title, ' '))) . '"' . ($title === 'Company' ? ' open' : '') . '><summary>' . e($title) . '</summary><div class="grid-2">';
        foreach ($fields as $f) {
            [$k, $l] = $f;
            $t = $f[2] ?? 'text';
            $v = biz($k);
            echo $t === 'bool' ? field($k, $l, in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true), ['type' => 'checkbox']) : field($k, $l, $v, ['type' => $t === 'area' ? 'textarea' : ($t === 'bool' ? 'checkbox' : $t), 'rows' => 4, 'class' => $t === 'area' ? 'span-2' : '']);
        }
        echo '</div></details>';
    }
    echo '<button class="btn btn-primary" type="submit">Save business settings</button></form><h2>Business hours</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="hours"><div class="table-wrap"><table class="table"><thead><tr><th>Day</th><th>Closed</th><th>Opens</th><th>Closes</th></tr></thead><tbody>';
    $hrs = [];
    foreach (db_all('SELECT * FROM business_hours') as $h) {
        $hrs[(int)$h['day_of_week']] = $h;
    }
    foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $d => $n) {
        echo '<tr><th scope="row">' . $n . '</th><td><input type="checkbox" name="closed[' . $d . ']" value="1" aria-label="' . $n . ' closed"' . (!empty($hrs[$d]['is_closed']) ? ' checked' : '') . '></td><td><input type="time" name="open[' . $d . ']" value="' . e($hrs[$d]['open_time'] ?? '09:00') . '" aria-label="' . $n . ' opens"></td><td><input type="time" name="close[' . $d . ']" value="' . e($hrs[$d]['close_time'] ?? '17:00') . '" aria-label="' . $n . ' closes"></td></tr>';
    }
    echo '</tbody></table></div><button class="btn btn-primary" type="submit">Save hours</button></form><h2>Holiday closures</h2>' . tbl(['Date', 'Name', ''], array_map(static fn($h) => [e($h['holiday_date']), e($h['name']), '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="holiday_del"><input type="hidden" name="id" value="' . (int)$h['id'] . '"><button class="btn btn-sm btn-danger" type="submit">Remove</button></form>'], db_all('SELECT * FROM holiday_hours ORDER BY holiday_date')))
        . '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="holiday_add">' . field('date', 'Date', '', ['type' => 'date', 'required' => true]) . field('name', 'Name', '') . '<button class="btn btn-outline" type="submit">Add closure</button></form>';
    dash_end();
}

/* ===================== APPEARANCE ===================== */

function mod_appearance(string $kind): void
{
    dash_start($kind === 'appearance' || $kind === 'themes' || $kind === 'branding' ? 'admin' : 'admin', ucfirst($kind), 'appearance.manage');
    if (is_post()) {
        $a = post('action');
        if ($a === 'colors') {
            foreach (['brand_primary', 'brand_highlight'] as $k) {
                if (preg_match('/^#[0-9A-Fa-f]{6}$/', post($k))) {
                    db_exec('UPDATE theme_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?', [strtoupper(post($k)), now_utc(), $k]);
                }
            }
        } elseif ($a === 'default_theme' && in_array(post('theme'), ['dark', 'light', 'system'], true)) {
            biz_set('app_default_theme', post('theme'));
            db_exec('UPDATE theme_settings SET setting_value = ? WHERE setting_key = ?', [post('theme'), 'default_theme']);
        } elseif ($a === 'reset') {
            biz_set('app_default_theme', 'dark');
            db_exec('UPDATE theme_settings SET setting_value = ? WHERE setting_key = ?', ['#D60000', 'brand_primary']);
            db_exec('UPDATE theme_settings SET setting_value = ? WHERE setting_key = ?', ['#FF2020', 'brand_highlight']);
            db_exec('UPDATE theme_settings SET setting_value = ? WHERE setting_key = ?', ['dark', 'default_theme']);
        } elseif ($a === 'preset' && db_one('SELECT id FROM theme_presets WHERE slug = ?', [post('slug')])) {
            db_exec('UPDATE theme_settings SET setting_value = ? WHERE setting_key = ?', [post('slug'), 'preset']);
        } elseif ($a === 'logo' && in_array(post('variant'), ['dark', 'light'], true)) {
            $f = uploaded_files('logo')[0] ?? null;
            $ok = $f && ($f['error'] === UPLOAD_ERR_OK) && (int)$f['size'] < 2097152 && (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) === 'image/png' && getimagesize($f['tmp_name']) !== false;
            if ($ok) {
                $dest = app_path('assets/images/branding/logo-' . post('variant') . '.png');
                @copy($dest, $dest . '.prev');
                move_uploaded_file($f['tmp_name'], $dest) ? flash('success', 'Logo replaced.') : flash('error', 'Could not store the logo.');
                audit('branding.logo', 'branding', post('variant'));
            } else {
                flash('error', 'Upload a PNG image under 2 MB.');
            }
            self_redirect();
        }
        audit('appearance.' . $a, 'theme_settings');
        flash('success', 'Appearance saved.');
        self_redirect();
    }
    echo '<div class="alert alert-info"><span aria-hidden="true">ℹ</span> <span>Dark mode is mandatory and permanently available. These options choose the <em>default</em> for new visitors; Light and System remain selectable by every user.</span></div><div class="panel-grid">';
    if ($kind !== 'branding') {
        echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="default_theme"><h2>Default theme</h2>' . radio_group('theme', 'Default for new visitors', ['dark' => 'Dark (recommended)', 'light' => 'Light', 'system' => 'System default'], theme_default()) . '<button class="btn btn-primary" type="submit">Save default</button></form>';
        echo '<div class="card"><h2>Presets</h2>' . tbl(['Preset', 'Description', ''], array_map(static fn($p) => [e($p['name']) . (theme_setting('preset') === $p['slug'] ? ' <span class="badge badge-success">Active</span>' : ''), e((string)$p['description']), '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="preset"><input type="hidden" name="slug" value="' . e($p['slug']) . '"><button class="btn btn-sm btn-outline" type="submit">Use</button></form>'], db_all('SELECT * FROM theme_presets'))) . '</div>';
    }
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="colors"><h2>Brand colors</h2>' . field('brand_primary', 'Primary (Dowe Red default #D60000)', theme_setting('brand_primary', '#D60000'), ['type' => 'text', 'pattern' => '#[0-9A-Fa-f]{6}']) . field('brand_highlight', 'Interactive highlight (default #FF2020)', theme_setting('brand_highlight', '#FF2020'), ['pattern' => '#[0-9A-Fa-f]{6}'])
        . '<p class="muted small">Keep sufficient contrast: buttons use white text on the primary color.</p><button class="btn btn-primary" type="submit">Save colors</button></form>';
    if ($kind === 'branding') {
        foreach (['dark' => 'dark backgrounds', 'light' => 'light backgrounds'] as $v => $l) {
            echo '<form method="post" enctype="multipart/form-data" class="card">' . csrf_field() . '<input type="hidden" name="action" value="logo"><input type="hidden" name="variant" value="' . $v . '"><h2>Logo for ' . $l . '</h2><p><img src="' . e(asset('images/branding/logo-' . $v . '.png')) . '" alt="Current ' . $v . ' logo" width="220" style="background:' . ($v === 'dark' ? '#0D0D0D' : '#fff') . ';padding:8px"></p>'
                . field('logo', 'Replace (PNG, max 2 MB)', '', ['type' => 'file', 'required' => true, 'attrs' => ' accept="image/png"']) . '<button class="btn btn-outline" type="submit">Upload</button></form>';
        }
    }
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="reset"><h2>Reset appearance</h2><p class="muted">Restores the dark default and official brand colors.</p><button class="btn btn-danger" type="submit" data-confirm="Reset appearance settings to defaults?">Reset to defaults</button></form></div>';
    echo '<h2>Preview</h2><div class="grid-2"><div class="card" data-theme="dark" style="background:#0D0D0D;color:#fff">' . logo_img('logo', 180) . '<p>Dark preview</p><button class="btn btn-primary" type="button">Button</button></div><div class="card" data-theme="light" style="background:#fff;color:#111">' . logo_img('logo', 180) . '<p>Light preview</p><button class="btn btn-primary" type="button">Button</button></div></div>';
    dash_end();
}

function mod_integrations(): void
{
    require_permission('integrations.manage');
    if (!can('dashboard.admin')) { deny_access(); }
    use_extras('api-keys', 'ai-chat');
    if (is_post()) {
        if (post('action') === 'create_api_key') {
            $scopes = [];
            if (post_bool('booking_scope')) { $scopes[] = 'booking.write'; }
            if (post_bool('calendar_scope') && can('appointments.manage')) { $scopes[] = 'calendar.read'; }
            if (!post('key_label') || !$scopes) { flash('error', 'Name the key and select an allowed scope.'); }
            else {
                $_SESSION['new_integration_key'] = integration_key_create(post('key_label'), $scopes);
                flash('success', 'API key created. Copy it now; it will not be shown again.');
            }
            self_redirect();
        }
        if (post('action') === 'revoke_api_key') {
            $id = post('key_id');
            if (preg_match('/^[a-f0-9]{16}$/D', $id)) {
                db_exec("DELETE FROM integration_settings WHERE integration = 'api_keys' AND setting_key = ?", [$id]);
                audit('integration.key.revoke', 'api_key', $id);
                flash('success', 'API key revoked.');
            }
            self_redirect();
        }
        if (post('action') === 'save_ai') {
            $model = post('ai_model');
            if (!preg_match('/^[A-Za-z0-9_.:/-]{1,100}$/D', $model)) { flash('error', 'Enter a valid Ollama model name.'); }
            else {
                biz_set('ai_chat_model', $model);
                biz_set('ai_chat_enabled', post_bool('ai_enabled') ? 'true' : 'false');
                audit('integration.ai.settings', 'ai_chat', 'local');
                flash('success', 'AI chat settings saved.');
            }
            self_redirect();
        }
        if (post('action') === 'test_mail') {
            $ok = mail_send((string)current_user()['email'], 'Test email from ' . company_name(), 'If you received this, email delivery works.');
            flash($ok ? 'success' : 'error', $ok ? 'Test email sent (or written to the local outbox log when SMTP is disabled).' : 'The test email could not be sent. Check SMTP settings.');
        } elseif (post('action') === 'save') {
            foreach (['whatsapp_number', 'voip_provider_url'] as $k) {
                $ex = db_one("SELECT id FROM integration_settings WHERE integration = 'messaging' AND setting_key = ?", [$k]);
                $ex ? db_exec('UPDATE integration_settings SET setting_value = ?, updated_at = ? WHERE id = ?', [post($k), now_utc(), $ex['id']]) : db_exec("INSERT INTO integration_settings (integration, setting_key, setting_value, updated_at) VALUES ('messaging',?,?,?)", [$k, post($k), now_utc()]);
            }
            flash('success', 'Saved.');
        }
        self_redirect();
    }
    dash_start('admin', 'Integrations', 'integrations.manage');
    echo tbl(['Integration', 'Status', 'Notes'], [['SMTP email', ok_badge(cfg_bool('MAIL_ENABLED') && cfg('MAIL_HOST') !== '', 'Enabled', 'Disabled (local outbox)'), 'Configure in Environment.'], ['Native website reviews', ok_badge(biz_bool('reviews_enabled', true), 'Enabled', 'Disabled'), 'Stored in this database; no third-party API required.'],
        ['Live chat', ok_badge(chat_on(), 'Enabled', 'Disabled'), 'Site-owned, no subscription.'], ['GitHub update checks', ok_badge(cfg('GITHUB_REPOSITORY') !== '', 'Repository set', 'Not configured'), 'Notification only.'], ['MySQL/MariaDB backup mirror', ok_badge(cfg_bool('MYSQL_BACKUP_ENABLED'), 'Enabled', 'Disabled'), 'Optional.']]);
    echo '<h2>API keys</h2><p>Use HTTPS and send <code>X-API-Key</code> with each supported integration request. Keep keys on a trusted server, never in public JavaScript.</p><p><a href="' . e(url('api/')) . '">API endpoint index</a></p>';
    if (!empty($_SESSION['new_integration_key'])) {
        echo '<div class="card"><strong>Copy this key now (shown once)</strong><p><code>' . e($_SESSION['new_integration_key']) . '</code></p></div>';
        unset($_SESSION['new_integration_key']);
    }
    $keys = [];
    foreach (db_all("SELECT setting_key, setting_value FROM integration_settings WHERE integration = 'api_keys' ORDER BY id DESC") as $row) {
        $k = json_decode($row['setting_value'], true);
        if (!is_array($k)) { continue; }
        $keys[] = [e($k['label'] ?? ''), e($row['setting_key']), e(implode(', ', $k['scopes'] ?? [])), e(fmt_dt($k['created'] ?? '')), '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="revoke_api_key"><input type="hidden" name="key_id" value="' . e($row['setting_key']) . '"><button class="btn btn-sm btn-danger" type="submit" data-confirm="Revoke this API key?">Revoke</button></form>'];
    }
    echo tbl(['Name', 'Key ID', 'Scopes', 'Created', 'Action'], $keys);
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="create_api_key">' . field('key_label', 'Key name', '', ['required' => true]) . '<label class="check"><input type="checkbox" name="booking_scope" value="1" checked> Create bookings</label>' . (can('appointments.manage') ? '<label class="check"><input type="checkbox" name="calendar_scope" value="1"> Read all appointments (includes customer names in titles)</label>' : '') . '<button class="btn btn-primary" type="submit">Generate API key</button></form>';
    echo '<h2>AI chat assistant</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="save_ai"><p>Optional local Ollama assistant for consenting customers when staff are offline. Human agents can take over. Uses localhost port 11434; no cloud API key required.</p><label class="check"><input type="checkbox" name="ai_enabled" value="1"' . (biz_bool('ai_chat_enabled') ? ' checked' : '') . '> Enable AI chat</label>' . field('ai_model', 'Ollama model', biz('ai_chat_model', 'qwen3:8b'), ['required' => true]) . '<button class="btn btn-primary" type="submit">Save AI settings</button></form>';
    $v = array_column(db_all("SELECT setting_key, setting_value FROM integration_settings WHERE integration = 'messaging'"), 'setting_value', 'setting_key');
    echo '<form method="post" class="card inline-form">' . csrf_field() . '<input type="hidden" name="action" value="save">' . field('whatsapp_number', 'WhatsApp number (optional)', (string)($v['whatsapp_number'] ?? ''), ['type' => 'tel']) . field('voip_provider_url', 'VoIP / messaging provider link (optional, https)', (string)($v['voip_provider_url'] ?? ''), ['type' => 'url'])
        . '<button class="btn btn-primary" type="submit">Save</button></form><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="test_mail"><button class="btn btn-outline" type="submit">Send test email to me</button></form>';
    dash_end();
}

/* ===================== ROLES, USERS, AUDIT ===================== */

function mod_roles_settings(): void
{
    dash_start('admin', 'Settings & roles', 'settings.manage');
    $roles = db_all('SELECT * FROM roles ORDER BY id');
    if (is_post()) {
        $a = post('action');
        if ($a === 'role_perms') {
            $r = db_one('SELECT * FROM roles WHERE id = ?', [post_int('role_id')]);
            if ($r && $r['slug'] !== 'super_admin') {
                db_exec('DELETE FROM role_permissions WHERE role_id = ?', [$r['id']]);
                foreach (db_all('SELECT id, slug FROM permissions') as $p) {
                    if (!empty($_POST['perm'][$p['slug']])) {
                        db_exec('INSERT INTO role_permissions (role_id, permission_id) VALUES (?,?)', [$r['id'], $p['id']]);
                    }
                }
                audit('role.permissions', 'role', $r['slug']);
                flash('success', 'Permissions for ' . $r['name'] . ' saved.');
            }
        } elseif ($a === 'user') {
            $uid = post_int('user_id');
            if ($uid !== user_id()) {
                db_exec('UPDATE users SET status = ?, updated_at = ? WHERE id = ?', [in_array(post('status'), ['active', 'suspended'], true) ? post('status') : 'active', now_utc(), $uid]);
                $role = db_one('SELECT * FROM roles WHERE slug = ?', [post('role')]);
                if ($role && ($role['slug'] !== 'super_admin' || has_role('super_admin'))) {
                    db_exec('DELETE FROM user_roles WHERE user_id = ?', [$uid]);
                    db_exec('INSERT INTO user_roles (user_id, role_id) VALUES (?,?)', [$uid, $role['id']]);
                }
                audit('user.update', 'user', $uid, post('status') . '/' . post('role'));
                flash('success', 'User updated.');
            } else {
                flash('error', 'You cannot change your own role or status.');
            }
        }
        self_redirect();
    }
    $perms = db_all('SELECT * FROM permissions ORDER BY group_name, slug');
    echo '<h2>Users</h2>';
    $roleOpts = array_column($roles, 'name', 'slug');
    $rows = [];
    foreach (db_all('SELECT * FROM users ORDER BY id LIMIT 300') as $u) {
        $cur = user_roles((int)$u['id'])[0] ?? 'customer';
        $rows[] = [e($u['display_name']), e($u['username']), e($u['email']), '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="user"><input type="hidden" name="user_id" value="' . (int)$u['id'] . '">' . field('role', 'Role', $cur, ['type' => 'select', 'options' => $roleOpts, 'attrs' => ' aria-label="Role"']) . field('status', 'Status', $u['status'], ['type' => 'select', 'options' => ['active' => 'Active', 'suspended' => 'Suspended'], 'attrs' => ' aria-label="Status"']) . '<button class="btn btn-sm btn-outline" type="submit">Save</button></form>'];
    }
    echo tbl(['Name', 'Username', 'Email', 'Role / status'], $rows) . '<h2>Role permissions</h2><p class="muted">Dashboard access never grants server-management permissions by itself. Super Administrator permissions are fixed. No permission can reinstall the application or remove the configuration lock - that capability does not exist.</p>';
    foreach ($roles as $r) {
        $has = array_column(db_all('SELECT p.slug FROM permissions p JOIN role_permissions rp ON rp.permission_id = p.id WHERE rp.role_id = ?', [$r['id']]), 'slug');
        echo '<details class="details"><summary>' . e($r['name']) . ' (' . count($has) . ' permissions)</summary><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="role_perms"><input type="hidden" name="role_id" value="' . (int)$r['id'] . '"><div class="grid-3">';
        foreach ($perms as $p) {
            echo '<label class="check"><input type="checkbox" name="perm[' . e($p['slug']) . ']" value="1"' . (in_array($p['slug'], $has, true) ? ' checked' : '') . ($r['slug'] === 'super_admin' ? ' disabled' : '') . '> <span><strong>' . e($p['slug']) . '</strong><small class="help">' . e((string)$p['description']) . '</small></span></label>';
        }
        echo '</div>' . ($r['slug'] === 'super_admin' ? '' : '<button class="btn btn-primary" type="submit">Save permissions</button>') . '</form></details>';
    }
    dash_end();
}

function mod_audit(): void
{
    dash_start('admin', 'Audit logs', 'audit.view');
    $q = query('q');
    $rows = db_all('SELECT a.*, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id' . ($q !== '' ? ' WHERE a.action LIKE ? OR a.detail LIKE ?' : '') . ' ORDER BY a.id DESC LIMIT 300', $q !== '' ? ['%' . $q . '%', '%' . $q . '%'] : []);
    echo '<form class="search-bar" method="get"><input type="search" name="q" value="' . e($q) . '" placeholder="Filter by action or detail" aria-label="Filter audit log"><button class="btn btn-outline" type="submit">Filter</button></form>'
        . tbl(['When', 'User', 'Action', 'Entity', 'Detail', 'IP'], array_map(static fn($a) => [e(fmt_dt($a['created_at'])), e((string)($a['username'] ?? 'system')), e($a['action']), e($a['entity_type'] . ' ' . $a['entity_id']), e(str_limit((string)$a['detail'], 80)), e((string)$a['ip_address'])], $rows));
    dash_end();
}

/* ===================== SERVER / INSTALLATION / DATABASE ===================== */

function mod_install_status(string $area): void
{
    dash_start($area, 'Installation status', 'install.status');
    $ev = installation_evidence();
    $rec = $ev['record'] ?? [];
    $cfgOk = $ev['config_exists'] && str_starts_with((string)cfg('APP_KEY', ''), 'base64:') && cfg_bool('APP_INSTALLED');
    echo '<div class="alert alert-info"><span aria-hidden="true">ℹ</span> <span>Read-only view. The installation lock cannot be removed, disabled or bypassed from the website. See docs/RECOVERY.md for the CLI-only recovery procedure.</span></div>'
        . kv_table(['Installed application version' => (string)($rec['installed_version'] ?? app_version()), 'Source version' => app_version(), 'Installation date' => $rec ? fmt_dt($rec['installed_at']) : '—', 'Installation identifier' => (string)($rec['installation_id'] ?? '—'),
            'Active database engine' => strtoupper(db_driver()), 'Database schema version' => (string)($rec['schema_version'] ?? '—') . ' (code expects ' . APP_SCHEMA_VERSION . ')', 'Installation state' => $ev['state'],
            'Configuration lock' => ok_badge($ev['lock_valid'], 'Present & valid', 'Problem'), 'Installer disabled' => ok_badge($ev['state'] === 'installed' && (int)($rec['installer_locked'] ?? 0) === 1, 'Disabled', 'Check'),
            'Configuration integrity' => ok_badge($cfgOk, 'Intact', 'Check'), 'Database record' => ok_badge($ev['db_status'] === 'installed', 'system_installation present', 'Missing'),
            'Last installation-related event' => $ev['last_event'] ? $ev['last_event']['event_type'] . ' (' . $ev['last_event']['severity'] . ') · ' . fmt_dt($ev['last_event']['created_at']) : 'none']);
    echo '<h2>Recent installation events</h2>' . tbl(['When', 'Event', 'Severity', 'IP'], array_map(static fn($e) => [e(fmt_dt($e['created_at'])), e($e['event_type']), status_badge($e['severity'] === 'info' ? 'ok' : 'urgent'), e((string)$e['ip_address'])], db_all('SELECT * FROM installation_events ORDER BY id DESC LIMIT 25')));
    dash_end();
}

function mod_environment(): void
{
    dash_start('admin', 'Environment configuration', 'env.manage');
    $editable = ['APP_NAME' => 'text', 'APP_URL' => 'url', 'APP_TIMEZONE' => 'tz', 'APP_DEBUG' => 'bool', 'SESSION_LIFETIME_MINUTES' => 'number', 'APP_DEFAULT_THEME' => 'theme', 'MAIL_ENABLED' => 'bool', 'MAIL_HOST' => 'text', 'MAIL_PORT' => 'number', 'MAIL_USERNAME' => 'text', 'MAIL_PASSWORD' => 'secret',
        'MAIL_ENCRYPTION' => 'enc', 'MAIL_CA_FILE' => 'text', 'MAIL_FROM_ADDRESS' => 'email', 'MAIL_FROM_NAME' => 'text', 'DB_BACKUP_ENABLED' => 'bool', 'DB_BACKUP_INTERVAL' => 'interval', 'DB_BACKUP_RETENTION_DAYS' => 'number', 'MYSQL_BACKUP_ENABLED' => 'bool', 'MYSQL_HOST' => 'text', 'MYSQL_PORT' => 'number',
        'MYSQL_DATABASE' => 'text', 'MYSQL_USERNAME' => 'text', 'MYSQL_PASSWORD' => 'secret', 'GITHUB_REPOSITORY' => 'repo', 'GITHUB_UPDATE_CHECK_ENABLED' => 'bool', 'CHAT_ENABLED' => 'bool', 'CHAT_RETENTION_DAYS' => 'number'];
    if (is_post()) {
        $ch = [];
        $errs = [];
        foreach ($editable as $k => $t) {
            if (!array_key_exists($k, $_POST) && $t !== 'bool') {
                continue;
            }
            $v = $t === 'bool' ? post_bool($k) === 1 : (string)($_POST[$k] ?? '');
            if ($t === 'secret' && $v === '') {
                continue;
            }
            if (is_string($v)) {
                $v = trim($v);
            }
            $bad = match ($t) {
                'url' => !preg_match('#^https?://[^\s]+$#', (string)$v), 'tz' => !in_array($v, DateTimeZone::listIdentifiers(), true), 'number' => !ctype_digit((string)$v), 'email' => $v !== '' && !valid_email((string)$v),
                'theme' => !in_array($v, ['dark', 'light', 'system'], true), 'enc' => !in_array($v, ['tls', 'ssl', 'none'], true), 'interval' => !in_array($v, ['daily', 'weekly', 'monthly'], true), 'repo' => $v !== '' && !preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', (string)$v), default => false,
            };
            if ($bad) {
                $errs[] = "Invalid value for $k.";
            } else {
                $ch[$k] = $v;
            }
        }
        if ($errs) {
            flash('error', implode(' ', $errs));
        } else {
            $e = env_save($ch);
            $e ? flash('error', implode(' ', $e)) : (audit('env.update', 'config', null, implode(',', array_keys($ch))) || true ? flash('success', 'Configuration saved. Installation protection is unaffected.') : null);
        }
        self_redirect();
    }
    echo '<div class="alert alert-info"><span aria-hidden="true">ℹ</span> <span><strong>Precedence:</strong> OS environment variable <code>DOWE_&lt;KEY&gt;</code> &gt; <code>config.php</code> &gt; <code>config.php.example</code> defaults. Public company details saved under Business settings override the <code>COMPANY_*</code> values. Secrets stay server-side and are never displayed.</span></div><form method="post" class="card">' . csrf_field() . '<div class="grid-2">';
    foreach ($editable as $k => $t) {
        $v = (string)cfg($k, '');
        if ($t === 'secret') {
            echo field($k, $k, '', ['type' => 'password', 'autocomplete' => 'new-password', 'help' => $v !== '' ? 'Saved - leave blank to keep.' : 'Not set']);
        } elseif ($t === 'bool') {
            echo field($k, $k, cfg_bool($k), ['type' => 'checkbox']);
        } elseif ($t === 'tz') {
            echo field($k, $k, $v, ['type' => 'select', 'options' => array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers())]);
        } elseif (in_array($t, ['theme', 'enc', 'interval'], true)) {
            $o = ['theme' => ['dark' => 'dark', 'light' => 'light', 'system' => 'system'], 'enc' => ['tls' => 'tls', 'ssl' => 'ssl', 'none' => 'none'], 'interval' => ['daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly']][$t];
            echo field($k, $k, $v, ['type' => 'select', 'options' => $o]);
        } else {
            echo field($k, $k, $v, ['type' => $t === 'number' ? 'number' : 'text']);
        }
    }
    echo '</div><button class="btn btn-primary" type="submit">Validate &amp; save</button></form><h2>Protected values (read-only)</h2>' . kv_table(['APP_INSTALLED / INSTALLER_*' => 'Locked by the permanent configuration lock - informational only', 'Lock location' => 'storage/config.lock (fixed)', 'APP_KEY' => 'hidden', 'DB_CONNECTION' => strtoupper(db_driver()) . ' (change through Database → migration)', 'XAMPP_*' => 'Managed on the XAMPP page']);
    dash_end();
}

function mod_xampp_admin(): void
{
    dash_start('admin', 'XAMPP configuration', 'xampp.manage');
    $ov = ['XAMPP_PHP_PATH' => 'PHP executable', 'XAMPP_APACHE_PATH' => 'Apache executable', 'XAMPP_MYSQL_PATH' => 'MySQL/MariaDB client', 'XAMPP_MYSQLDUMP_PATH' => 'Backup utility', 'XAMPP_PHP_INI_PATH' => 'php.ini'];
    if (is_post()) {
        $a = post('action');
        if ($a === 'save' || $a === 'restore') {
            if ($a === 'restore') {
                $h = db_one('SELECT * FROM xampp_settings WHERE id = ? AND is_valid = 1', [post_int('id')]);
                $new = $h ? ['XAMPP_PATH' => $h['xampp_path'], 'XAMPP_DOCUMENT_ROOT' => $h['document_root']] + (json_decode((string)$h['overrides'], true) ?: []) : null;
            } else {
                $new = ['XAMPP_PATH' => path_normalize(post('xampp_path')), 'XAMPP_DOCUMENT_ROOT' => path_normalize(post('xampp_docroot')), 'XAMPP_AUTO_DETECT' => post_bool('auto')];
                foreach ($ov as $k => $l) {
                    $new[$k] = path_normalize(post($k));
                }
            }
            if (!$new) {
                flash('error', 'Saved settings not found.');
            } else {
                $v = xampp_validate((string)$new['XAMPP_PATH'], (string)$new['XAMPP_DOCUMENT_ROOT']);
                foreach ($ov as $k => $l) {
                    $key = array_search($k, xampp_override_map(), true);
                    if (!empty($new[$k]) && $key !== false && xampp_resolve((string)$new['XAMPP_PATH'], [$key => $new[$k]])[$key]['source'] !== 'override') {
                        $v['errors'][] = "$l override is not a valid absolute path to the expected executable.";
                    }
                }
                if ($v['errors']) {
                    flash('error', implode(' ', $v['errors']));
                } else {
                    $e = env_save($new);
                    if ($e) {
                        flash('error', implode(' ', $e));
                    } else {
                        db_exec('INSERT INTO xampp_settings (xampp_path, document_root, overrides, is_valid, note, created_by, created_at) VALUES (?,?,?,1,?,?,?)', [$new['XAMPP_PATH'], $new['XAMPP_DOCUMENT_ROOT'], json_encode(array_intersect_key($new, $ov)), $a === 'restore' ? 'restored' : 'saved', user_id(), now_utc()]);
                        audit('xampp.update', 'config', null, $new['XAMPP_PATH']);
                        flash('success', 'XAMPP configuration saved' . ($v['warnings'] ? ' (' . count($v['warnings']) . ' warning(s))' : '') . '. Installation protection is unaffected.');
                    }
                }
            }
        }
        self_redirect();
    }
    $r = xampp_report();
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="save"><div class="grid-2">' . field('xampp_path', 'XAMPP_PATH', $r['xampp_path'], ['required' => true, 'help' => 'Any drive; spaces and / or \\ accepted.']) . field('xampp_docroot', 'XAMPP_DOCUMENT_ROOT', $r['document_root'], ['required' => true]) . '</div>';
    foreach ($ov as $k => $l) {
        echo field($k, $l . ' override (optional)', (string)cfg($k, ''));
    }
    echo field('auto', 'Allow automatic detection suggestions', cfg_bool('XAMPP_AUTO_DETECT', true), ['type' => 'checkbox']) . '<button class="btn btn-primary" type="submit">Validate &amp; save</button></form>';
    echo '<h2>Validation</h2>' . ($r['validation']['errors'] ? '<div class="alert alert-error"><span>' . e(implode(' ', $r['validation']['errors'])) . '</span></div>' : '<div class="alert alert-success"><span>Path format is valid.</span></div>');
    foreach ($r['validation']['warnings'] as $w) {
        echo '<div class="alert alert-warning"><span>' . e($w) . '</span></div>';
    }
    echo '<h2>Resolved components</h2>' . tbl(['Component', 'Path', 'Source', 'Status'], array_map(static fn($c) => [e($c['label']), '<code>' . e($c['path']) . '</code>', e($c['source']), $c['exists'] ? '<span class="badge badge-success">✔ Found</span>' : '<span class="badge badge-warning">Not found' . ($c['optional'] ? ' (optional)' : '') . '</span>'], $r['components']));
    echo '<h2>Detected installations</h2>' . tbl(['Path', 'Source'], array_map(static fn($f) => ['<code>' . e($f['path']) . '</code>', e($f['source'])], xampp_detect())) . '<p class="muted small">Detection only suggests paths; it never replaces a valid configured path.</p>';
    echo '<h2>Previously saved settings</h2>' . tbl(['Saved', 'XAMPP_PATH', 'Document root', ''], array_map(static fn($h) => [e(fmt_dt($h['created_at'])), '<code>' . e($h['xampp_path']) . '</code>', '<code>' . e($h['document_root']) . '</code>', '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="' . (int)$h['id'] . '"><button class="btn btn-sm btn-outline" type="submit">Restore</button></form>'], db_all('SELECT * FROM xampp_settings ORDER BY id DESC LIMIT 10')));
    dash_end();
}

function mod_server_settings(): void
{
    dash_start('admin', 'Server settings', 'env.manage');
    $d = diag_report();
    echo '<p class="muted">Server-level values reported by PHP (read-only). Change them in php.ini / Apache and restart the service. Configuration values are on the Environment page.</p>'
        . kv_table(['PHP version' => $d['php']['version'], 'PHP SAPI' => $d['php']['sapi'], 'php.ini' => diag_sanitize($d['php']['ini']), 'memory_limit' => $d['php']['memory'], 'upload_max_filesize' => $d['php']['upload_max'], 'HTTPS in use' => $d['server']['https'], 'Web server' => $d['server']['software'],
            'Session lifetime (min)' => (string)cfg_int('SESSION_LIFETIME_MINUTES', 120), 'Display errors' => (bool)ini_get('display_errors'), 'Debug mode' => cfg_bool('APP_DEBUG')]);
    dash_end();
}

function mod_database(): void
{
    dash_start('admin', 'Database management', 'database.admin');
    if (is_post()) {
        if (post('action') === 'sync') {
            $r = mysql_sync(user_id());
            $r['ok'] ? flash('success', 'Synchronized ' . $r['tables'] . ' tables / ' . $r['rows'] . ' rows to MySQL/MariaDB and verified.') : flash('error', 'Synchronization failed: ' . $r['error']);
        } elseif (post('action') === 'migrate') {
            if (post('confirm') !== 'MIGRATE') {
                flash('error', 'Type MIGRATE to confirm.');
            } else {
                $r = engine_migrate(post('target') === 'mysql' ? 'mysql' : 'sqlite', user_id());
                $r['ok'] ? flash('success', 'Migrated and verified (' . $r['rows'] . ' rows). The active database was switched.') : flash('error', $r['error']);
            }
        } elseif (post('action') === 'migrations') {
            backup_create('pre-update', user_id());
            try {
                $n = db_migrate(db());
                flash('success', $n ? 'Applied: ' . implode(', ', $n) : 'Nothing to apply.');
            } catch (Throwable $e) {
                flash('error', 'Migration failed: ' . ($e instanceof PDOException ? 'database error' : $e->getMessage()));
            }
        }
        self_redirect();
    }
    $pend = array_values(array_filter(db_migration_files(db_driver()), static fn($f) => (int)db_val('SELECT COUNT(*) FROM database_migrations WHERE migration = ?', [basename($f, '.sql')]) === 0));
    $dg = diag_report()['db'];
    echo kv_table(['Active engine' => strtoupper($dg['driver']), 'Version' => $dg['version'], 'Connection' => ok_badge($dg['connected']), 'Integrity' => ok_badge(!$dg['integrity'], 'OK', implode('; ', $dg['integrity'])), 'Pending migrations' => count($pend)]);
    echo '<div class="btn-row"><form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="sync"><button class="btn btn-outline" type="submit">Synchronize backup to MySQL/MariaDB</button></form>' . ($pend ? '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="migrations"><button class="btn btn-primary" type="submit">Apply ' . count($pend) . ' pending migration(s)</button></form>' : '') . '</div>';
    if ($pend) {
        echo '<p class="muted small">Pending: ' . e(implode(', ', array_map(static fn($f) => basename($f, '.sql'), $pend))) . '. Applying is safe to re-run.</p>';
    }
    echo '<h2>Table row counts</h2>' . tbl(['Table', 'Rows'], array_map(static fn($t) => [e($t), (int)db_val('SELECT COUNT(*) FROM ' . $t)], array_filter(db_tables(db()), static fn($t) => preg_match('/^[a-z_]+$/', $t) === 1)));
    echo '<h2>Synchronization history</h2>' . tbl(['Started', 'Direction', 'Status', 'Rows', 'Message'], array_map(static fn($l) => [e(fmt_dt($l['started_at'])), e($l['direction']), status_badge($l['status']), (int)$l['rows_synced'], e((string)$l['message'])], db_all('SELECT * FROM backup_sync_logs ORDER BY id DESC LIMIT 10')));
    $target = db_driver() === 'sqlite' ? 'mysql' : 'sqlite';
    echo '<form method="post" class="card"><h2>Switch database engine</h2><p>Controlled, validated migration to <strong>' . strtoupper($target) . '</strong>: a safety backup is taken, data is copied and verified table by table, and the active engine is switched only if verification passes.</p>' . csrf_field() . '<input type="hidden" name="action" value="migrate"><input type="hidden" name="target" value="' . $target . '">'
        . field('confirm', 'Type MIGRATE to confirm', '', ['required' => true]) . '<button class="btn btn-danger" type="submit">Migrate to ' . strtoupper($target) . '</button></form>';
    dash_end();
}

function mod_backups(): void
{
    if (query_int('download')) {
        require_permission('backups.download');
        $b = db_one('SELECT * FROM database_backups WHERE id = ?', [query_int('download')]);
        $f = $b ? backup_path($b) : '';
        if (!$b || !is_file($f)) {
            render_error_page(404);
        }
        audit('backup.download', 'database_backup', $b['id']);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $b['filename']) . '"');
        header('Content-Length: ' . filesize($f));
        readfile($f);
        exit;
    }
    dash_start('admin', 'Backups', 'backups.manage');
    if (is_post()) {
        $a = post('action');
        if ($a === 'create') {
            $r = backup_create('manual', user_id());
            $r['ok'] ? flash('success', 'Backup created and verified: ' . $r['file']) : flash('error', $r['error']);
        } elseif ($a === 'verify') {
            $b = db_one('SELECT * FROM database_backups WHERE id = ?', [post_int('id')]);
            $ok = $b && backup_verify_file(backup_path($b), $b['engine']);
            if ($b) {
                db_exec('UPDATE database_backups SET verified = ?, status = ? WHERE id = ?', [$ok ? 1 : 0, $ok ? 'ok' : 'failed', $b['id']]);
            }
            flash($ok ? 'success' : 'error', $ok ? 'Backup verified.' : 'Verification failed.');
        } elseif ($a === 'restore' && can('database.restore')) {
            if (post('confirm') !== 'RESTORE') {
                flash('error', 'Type RESTORE to confirm.');
            } else {
                $r = backup_restore(post_int('id'), user_id());
                $r['ok'] ? flash('success', 'Database restored. Installation protection was not touched.') : flash('error', $r['error']);
            }
        }
        self_redirect();
    }
    $rows = [];
    foreach (db_all('SELECT * FROM database_backups ORDER BY id DESC LIMIT 60') as $b) {
        $act = '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$b['id'] . '"><button class="btn btn-sm btn-outline" name="action" value="verify" type="submit">Verify</button></form>' . (can('backups.download') ? ' <a class="btn btn-sm btn-outline" href="?download=' . (int)$b['id'] . '">Download</a>' : '');
        if (can('database.restore') && $b['engine'] === db_driver() && $b['status'] === 'ok') {
            $act .= '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$b['id'] . '"><input type="hidden" name="action" value="restore"><input type="text" name="confirm" placeholder="type RESTORE" aria-label="Type RESTORE to confirm" style="width:9rem"><button class="btn btn-sm btn-danger" type="submit">Restore</button></form>';
        }
        $rows[] = [e(fmt_dt($b['created_at'])), e($b['filename']), e(strtoupper($b['engine'])), e(number_format((int)$b['size_bytes'] / 1024, 1)) . ' KB', e($b['kind']), status_badge($b['status']) . ($b['verified'] ? ' ✔' : ''), $act];
    }
    echo '<form method="post" class="toolbar">' . csrf_field() . '<input type="hidden" name="action" value="create"><button class="btn btn-primary" type="submit">Create backup now</button><span class="muted small">Backups are stored in database/backups/ (never public). config.lock is excluded from backups and downloads.</span></form>' . tbl(['Created', 'File', 'Engine', 'Size', 'Kind', 'Status', 'Actions'], $rows);
    $php = path_join((string)cfg('XAMPP_PATH', 'B:/xampp'), 'php/php.exe');
    echo '<div class="card"><h2>Scheduled backups (Windows Task Scheduler)</h2><pre class="code">schtasks /Create /SC DAILY /ST 02:00 /TN "DoweTech Backup" /TR "\"' . e($php) . '\" \"' . e(APP_ROOT) . '/cron/backups.php\""</pre><p class="muted small">Or run scripts/windows/configure-scheduler.ps1. Frequency: ' . e((string)cfg('DB_BACKUP_INTERVAL', 'daily')) . ', retention ' . cfg_int('DB_BACKUP_RETENTION_DAYS', 30) . ' days.</p></div>';
    dash_end();
}

function mod_updates(string $area): void
{
    dash_start($area, 'Updates & versions', 'updates.manage');
    $res = null;
    if (is_post() && post('action') === 'check') {
        $res = updater_check();
        audit('update.check', 'application');
    }
    echo kv_table(['Installed version' => 'v' . app_version(), 'Schema version' => (string)(db_val('SELECT schema_version FROM system_installation ORDER BY id LIMIT 1') ?? '?'), 'GitHub repository' => (string)cfg('GITHUB_REPOSITORY', '') ?: 'not configured', 'Automatic updates' => 'Disabled by design - updates never overwrite files without an administrator']);
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="check"><button class="btn btn-primary" type="submit">Check for updates</button></form>';
    if ($res) {
        echo $res['ok'] ? '<div class="card"><h2>' . ($res['newer'] ? 'Update available: v' . e($res['latest']) : 'You are up to date (v' . e($res['latest']) . ')') . '</h2>' . ($res['url'] ? '<p><a class="btn btn-outline" href="' . e($res['url']) . '" target="_blank" rel="noopener noreferrer">Open release page / download</a></p>' : '') . '<pre class="code">' . e(str_limit($res['notes'], 1500)) . '</pre><p class="muted small">Before updating: create a backup, copy the new files over the old ones EXCLUDING config.php, storage/ and uploads/, then apply migrations in Database management. config.lock is never touched by updates.</p></div>' : '<div class="alert alert-warning"><span>' . e($res['error']) . '</span></div>';
    }
    echo '<h2>Version history</h2>' . tbl(['When', 'Version', 'Kind', 'Status'], array_map(static fn($v) => [e(fmt_dt($v['checked_at'])), 'v' . e($v['version']), e($v['kind']), status_badge($v['status'] === 'available' ? 'warning' : 'ok')], updater_history()));
    dash_end();
}

/* ===================== WEBMASTER ===================== */

function mod_webmaster_dashboard(): void
{
    dash_start('webmaster', 'Dashboard', 'webmaster.dashboard');
    $ev = installation_evidence();
    $c = static fn(string $s): int => (int)db_val($s);
    echo '<div class="stat-grid"><div class="stat"><span class="v">' . $c("SELECT COUNT(*) FROM webmaster_tickets WHERE status IN ('open','in_progress','waiting')") . '</span><span class="l">Open tickets</span></div><div class="stat danger"><span class="v">' . $c("SELECT COUNT(*) FROM webmaster_tickets WHERE priority = 'urgent' AND status NOT IN ('resolved','closed')") . '</span><span class="l">Urgent tickets</span></div>'
        . '<div class="stat"><span class="v">v' . e(app_version()) . '</span><span class="l">Application version</span></div><div class="stat"><span class="v">' . ($ev['lock_valid'] ? '✔' : '✖') . '</span><span class="l">Configuration lock (read-only)</span></div></div><div class="panel-grid">';
    echo '<section class="panel"><h2>System health</h2>' . kv_table(['Database' => ok_badge(db_ready()), 'Installation' => ok_badge($ev['state'] === 'installed', 'Installed', $ev['state']), 'PHP' => PHP_VERSION, 'Maintenance mode' => ok_badge(db_val("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'") !== '1', 'Off', 'ON')]) . '</section>';
    echo '<section class="panel"><h2>Recent tickets</h2>' . tbl(['Ticket', 'Subject', 'Status'], array_map(static fn($t) => ['<a href="tickets.php?id=' . (int)$t['id'] . '">' . e($t['ticket_number']) . '</a>', e(str_limit($t['subject'], 30)), status_badge($t['status'])], db_all('SELECT * FROM webmaster_tickets ORDER BY id DESC LIMIT 6'))) . '</section></div>';
    dash_end();
}

function mod_webmaster_messages(): void
{
    dash_start('webmaster', 'Ticket messages', 'tickets.manage');
    echo tbl(['When', 'Ticket', 'From', 'Message'], array_map(static fn($m) => [e(fmt_dt($m['created_at'])), '<a href="tickets.php?id=' . (int)$m['ticket_id'] . '">' . e($m['ticket_number']) . '</a>', e($m['author_name']), e(str_limit($m['body'], 100))],
        db_all('SELECT m.*, t.ticket_number FROM webmaster_ticket_messages m JOIN webmaster_tickets t ON t.id = m.ticket_id WHERE m.is_internal = 0 ORDER BY m.id DESC LIMIT 60')));
    dash_end();
}

function mod_error_logs(): void
{
    dash_start('webmaster', 'Error logs', 'logs.view');
    $ch = in_array(query('log'), ['application', 'installation', 'security', 'backup'], true) ? query('log') : 'application';
    echo pill_tabs(['application' => 'Application', 'security' => 'Security', 'installation' => 'Installation', 'backup' => 'Backup'], $ch, 'log') . '<p class="muted small">Sanitized: server paths and credentials are masked. Last 80 entries.</p><pre class="log-view">' . e(diag_error_tail($ch, 80)) . '</pre>';
    dash_end(['webmaster']);
}

function mod_system_health(): void
{
    dash_start('webmaster', 'System health', 'server.diagnostics');
    $d = diag_report();
    $rows = [['PHP ≥ 8.2', ok_badge(version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION, PHP_VERSION)], ['Database connection', ok_badge($d['db']['connected'])], ['Database integrity', ok_badge(!$d['db']['integrity'], 'OK', implode('; ', $d['db']['integrity']))]];
    foreach ($d['extensions'] as $x => $ok) {
        $rows[] = ['Extension ' . $x, ok_badge($ok, 'Loaded', in_array($x, ['gd', 'curl', 'intl', 'zip', 'pdo_mysql'], true) ? 'Missing (optional)' : 'Missing')];
    }
    foreach ($d['dirs'] as $l => $s) {
        $rows[] = ['Directory ' . $l, ok_badge($s['writable'], 'Writable', 'Not writable')];
    }
    echo tbl(['Check', 'Result'], $rows);
    dash_end();
}

function mod_server_diag(): void
{
    dash_start('webmaster', 'Server diagnostics', 'server.diagnostics');
    $d = diag_report();
    echo '<div class="panel-grid"><section class="panel"><h2>PHP</h2>' . kv_table(['Version' => $d['php']['version'], 'SAPI' => $d['php']['sapi'], 'php.ini' => diag_sanitize($d['php']['ini']), 'memory_limit' => $d['php']['memory'], 'upload_max_filesize' => $d['php']['upload_max']]) . '</section>'
        . '<section class="panel"><h2>Database</h2>' . kv_table(['Engine' => strtoupper($d['db']['driver']), 'Version' => $d['db']['version'], 'Connected' => ok_badge($d['db']['connected']), 'Integrity' => ok_badge(!$d['db']['integrity'])]) . '</section></div>'
        . '<h2>Extensions</h2>' . tbl(['Extension', 'Loaded'], array_map(static fn($k, $v) => [e($k), ok_badge($v, 'Yes', 'No')], array_keys($d['extensions']), $d['extensions'])) . '<h2>Directories</h2>' . tbl(['Directory', 'Exists', 'Writable'], array_map(static fn($k, $v) => [e($k), ok_badge($v['exists']), ok_badge($v['writable'])], array_keys($d['dirs']), $d['dirs']))
        . '<h2>Backup utilities</h2>' . kv_table(['mysqldump available' => $d['backup_utils']['mysqldump'], 'mysql client available' => $d['backup_utils']['mysql'], 'Native PDO backups' => 'always available']);
    dash_end();
}

function mod_xampp_diag(): void
{
    dash_start('webmaster', 'XAMPP diagnostics', 'server.diagnostics');
    $r = xampp_report();
    echo kv_table(['Operating system' => $r['os'], 'Configured XAMPP_PATH' => $r['xampp_path'], 'Configured document root' => $r['document_root'], 'Actual detected document root' => $r['detected_document_root'] ?: 'n/a', 'Document roots match' => $r['docroot_matches'], 'Application inside configured document root' => $r['installed_under_docroot'], 'PHP binary' => diag_sanitize($r['php_binary']), 'PHP version' => $r['php_version']])
        . tbl(['Component', 'Resolved path', 'Status'], array_map(static fn($c) => [e($c['label']), '<code>' . e($c['path']) . '</code>', $c['exists'] ? '<span class="badge badge-success">✔ Found</span>' : '<span class="badge badge-warning">Not found' . ($c['optional'] ? ' (optional)' : '') . '</span>'], $r['components']));
    echo '<p class="muted">Troubleshooting: confirm XAMPP_PATH/XAMPP_DOCUMENT_ROOT in Admin → XAMPP, and that Apache has AllowOverride All for the project directory. See docs/TROUBLESHOOTING.md.</p>';
    dash_end();
}

function mod_maintenance(): void
{
    dash_start('webmaster', 'Maintenance mode', 'maintenance.manage');
    $on = db_val("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'") === '1';
    if (is_post()) {
        db_exec("UPDATE system_settings SET setting_value = ?, updated_at = ? WHERE setting_key = 'maintenance_mode'", [$on ? '0' : '1', now_utc()]);
        audit('maintenance.toggle', 'system', null, $on ? 'off' : 'on');
        flash('success', 'Maintenance mode ' . ($on ? 'disabled' : 'enabled') . '.');
        self_redirect();
    }
    echo '<div class="card"><p>Maintenance mode is currently <strong>' . ($on ? 'ON' : 'OFF') . '</strong>. When on, visitors see a maintenance notice; staff can still sign in. This never affects installation protection.</p><form method="post">' . csrf_field() . '<button class="btn ' . ($on ? 'btn-primary' : 'btn-warn') . '" type="submit">' . ($on ? 'Disable' : 'Enable') . ' maintenance mode</button></form></div>';
    dash_end();
}
