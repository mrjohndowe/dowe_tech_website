<?php
/**
 * Live agent chat API (scope=chat). Site-owned: PHP + database only.
 * Guests authenticate with a random per-session token (stored hashed); agents with their account + chat.agent permission.
 * Every POST is CSRF protected by the bootstrap. Internal notes are never returned to customers.
 */
declare(strict_types=1);
require __DIR__ . '/_boot.php';
use_extras('ai-chat');

if (!chat_on()) {
    json_out(['ok' => false, 'error' => 'Live chat is disabled.'], 404);
}
chat_expire_stale();
$action = query('action', 'status');
$token = (string)($_SERVER['HTTP_X_CHAT_TOKEN'] ?? '');

/* ---------------- customer side ---------------- */
if (!str_starts_with($action, 'agent_')) {
    if ($action === 'status') {
        $any = false;
        foreach (array_keys(chat_departments()) as $d) {
            $any = $any || chat_agents($d) !== [];
        }
        $alt = '';
        if (!$any) {
            $alt = 'Prefer not to wait? <a href="' . e(url('service-request')) . '">Request service</a>, <a href="' . e(url('contact')) . '">email us</a>'
                . (company_tel_href() !== '' ? ' or <a href="' . e(company_tel_href()) . '">call ' . e(phone_display(company_phone())) . '</a>' : '') . '.';
        }
        json_out(['ok' => true, 'available' => $any, 'ai_available' => ai_chat_enabled(), 'text' => biz('chat_response_text'), 'alt' => $alt,
            'departments' => array_map(static fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(chat_departments()), chat_departments())]);
    }
    if ($action === 'start') {
        api_require_post();
        if (!rate_limit('chat-start-' . client_ip(), 6, 3600)) {
            json_out(['ok' => false, 'error' => 'Too many chats started. Please try again later or call us.'], 429);
        }
        $in = json_in();
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 120);
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $msg = mb_substr(trim((string)($in['message'] ?? '')), 0, 1000);
        $dept = array_key_exists((string)($in['department'] ?? ''), chat_departments()) ? (string)$in['department'] : 'general';
        if ($name === '' || !valid_email($email) || $msg === '') {
            json_out(['ok' => false, 'error' => 'Name, a valid email and a message are required.'], 422);
        }
        if (empty($in['consent'])) {
            json_out(['ok' => false, 'error' => 'Please accept the consent notice to continue.'], 422);
        }
        $agents = chat_agents($dept);
        $tok = random_token(16);
        $now = now_utc();
        $sid = db_insert('INSERT INTO live_chat_sessions (token_hash, user_id, guest_name, guest_email, department, status, consent_at, last_activity_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [hash('sha256', $tok), current_user() ? user_id() : null, $name, $email, $dept, $agents ? 'waiting' : 'offline_message', $now, $now, $now]);
        $first = chat_add($sid, 'customer', null, $msg, 'first');
        if (!$agents && $dept !== 'emergency' && ai_chat_enabled() && ($in['ai_consent'] ?? false) === true) {
            chat_add($sid, 'system', null, 'You opted in to our local AI assistant. Staff can still read and respond to this conversation.', 'ai-consent');
        }
        chat_add($sid, 'system', null, $agents ? 'Thanks! Please wait - an agent will join when available.' : 'No agent is online right now. Your message was saved and we will reply by email or phone. You can also request service or call us.');
        notify_permission('chat.agent', $agents ? 'new_chat' : 'offline_chat', ($agents ? 'New chat: ' : 'Offline chat message: ') . $name, str_limit($msg, 120), 'employee/messages.php', $dept === 'emergency' ? 'urgent' : 'high');
        ai_chat_reply($sid, $first);
        json_out(['ok' => true, 'token' => $tok, 'status' => $agents ? 'waiting' : 'offline_message']);
    }
    $s = chat_session_by_token($token);
    if (!$s || (int)$s['blocked'] === 1) {
        json_out(['ok' => false, 'error' => 'Chat session not found.'], 404);
    }
    $sid = (int)$s['id'];
    if ($action === 'poll') {
        $since = query_int('since');
        $msgs = chat_messages($sid, $since, false);
        db_exec("UPDATE live_chat_messages SET is_read = 1 WHERE session_id = ? AND sender_type = 'agent' AND is_read = 0", [$sid]);
        $typing = $s['agent_typing_at'] && strtotime($s['agent_typing_at'] . ' UTC') > time() - 6;
        json_out(['ok' => true, 'status' => $s['status'], 'agent' => $s['status'] === 'active' ? chat_agent_name($s) : '', 'typing' => (bool)$typing, 'messages' => $msgs]);
    }
    api_require_post();
    if ($action === 'send') {
        $in = json_in();
        if ($s['status'] === 'closed') {
            json_out(['ok' => false, 'error' => 'This chat has ended.'], 409);
        }
        if (!rate_limit('chat-send-' . $sid, 40, 60)) {
            json_out(['ok' => false, 'error' => 'You are sending messages too quickly.'], 429);
        }
        $body = trim((string)($in['body'] ?? ''));
        if ($body === '') {
            json_out(['ok' => false, 'error' => 'Empty message.'], 422);
        }
        $id = chat_add($sid, 'customer', current_user() ? user_id() : null, $body, (string)($in['client_id'] ?? '') ?: null);
        if ($s['agent_user_id']) {
            notify_user((int)$s['agent_user_id'], 'chat_message', 'Chat: ' . $s['guest_name'], str_limit($body, 100), 'employee/messages.php');
        }
        ai_chat_reply($sid, $id);
        json_out(['ok' => true, 'id' => $id]);
    }
    if ($action === 'typing') {
        db_exec('UPDATE live_chat_sessions SET customer_typing_at = ? WHERE id = ?', [now_utc(), $sid]);
        json_out(['ok' => true]);
    }
    if ($action === 'close') {
        chat_close($sid, 'The customer ended the chat.');
        json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}

/* ---------------- agent side ---------------- */
require_permission('chat.agent');
$me = user_id();
$emp = chat_my_employee();
if ($action === 'agent_list') {
    $rows = db_all("SELECT s.* FROM live_chat_sessions s WHERE s.status IN ('waiting','active','offline_message') AND (s.status <> 'active' OR s.agent_user_id = ?" . (can('settings.manage') ? ' OR 1 = 1' : '') . ') ORDER BY s.id DESC LIMIT 60', [$me]);
    $out = [];
    foreach ($rows as $s) {
        $out[] = ['id' => (int)$s['id'], 'name' => $s['guest_name'], 'status' => $s['status'], 'department' => $s['department'],
            'unread' => (int)db_val("SELECT COUNT(*) FROM live_chat_messages WHERE session_id = ? AND sender_type = 'customer' AND is_read = 0", [$s['id']])];
    }
    json_out(['ok' => true, 'sessions' => $out, 'me' => ['status' => $emp['chat_status'] ?? 'offline', 'enabled' => (bool)($emp['chat_enabled'] ?? 0)]]);
}
if ($action === 'agent_poll') {
    $s = db_one('SELECT * FROM live_chat_sessions WHERE id = ?', [query_int('session')]);
    if (!$s || !chat_agent_can($s)) {
        json_out(['ok' => false, 'error' => 'Not available.'], 403);
    }
    $msgs = chat_messages((int)$s['id'], query_int('since'), true);
    if ($s['agent_user_id'] && (int)$s['agent_user_id'] === $me) {
        db_exec("UPDATE live_chat_messages SET is_read = 1 WHERE session_id = ? AND sender_type = 'customer' AND is_read = 0", [$s['id']]);
    }
    $req = $s['request_id'] ? db_val('SELECT tracking_number FROM service_requests WHERE id = ?', [$s['request_id']]) : null;
    json_out(['ok' => true, 'messages' => $msgs, 'session' => ['name' => $s['guest_name'], 'email' => $s['guest_email'], 'department' => $s['department'], 'status' => $s['status'], 'request' => $req]]);
}
api_require_post();
$in = json_in();
$s = db_one('SELECT * FROM live_chat_sessions WHERE id = ?', [(int)($in['session'] ?? 0)]);
if ($action === 'agent_status') {
    $st = in_array($in['status'] ?? '', ['online', 'away', 'offline'], true) ? $in['status'] : 'offline';
    if (!$emp) {
        json_out(['ok' => false, 'error' => 'You have no employee profile.'], 422);
    }
    db_exec('UPDATE employees SET chat_status = ? WHERE user_id = ?', [$st, $me]);
    json_out(['ok' => true]);
}
if (!$s || !chat_agent_can($s)) {
    json_out(['ok' => false, 'error' => 'Not available.'], 403);
}
$sid = (int)$s['id'];
switch ($action) {
    case 'agent_accept':
        if ($s['status'] === 'waiting' || $s['status'] === 'offline_message') {
            db_exec("UPDATE live_chat_sessions SET status = 'active', agent_user_id = ?, last_activity_at = ? WHERE id = ?", [$me, now_utc(), $sid]);
            db_exec('INSERT INTO live_chat_participants (session_id, user_id, role, joined_at) VALUES (?,?,?,?)', [$sid, $me, 'agent', now_utc()]);
            chat_add($sid, 'system', null, current_user()['display_name'] . ' joined the chat.');
            audit('chat.accept', 'live_chat_session', $sid);
        }
        break;
    case 'agent_send':
        if ($s['status'] !== 'active' || ((int)$s['agent_user_id'] !== $me && !can('settings.manage'))) {
            json_out(['ok' => false, 'error' => 'Accept the chat first.'], 409);
        }
        $b = trim((string)($in['body'] ?? ''));
        if ($b === '') {
            json_out(['ok' => false, 'error' => 'Empty message.'], 422);
        }
        chat_add($sid, 'agent', $me, $b);
        break;
    case 'agent_transfer':
        $to = (int)($in['to'] ?? 0);
        if (!db_one('SELECT user_id FROM employees WHERE user_id = ? AND chat_enabled = 1', [$to])) {
            json_out(['ok' => false, 'error' => 'That employee is not a chat agent.'], 422);
        }
        db_exec('UPDATE live_chat_sessions SET agent_user_id = ?, status = ? WHERE id = ?', [$to, 'active', $sid]);
        db_exec('INSERT INTO live_chat_participants (session_id, user_id, role, joined_at) VALUES (?,?,?,?)', [$sid, $to, 'agent', now_utc()]);
        chat_add($sid, 'system', null, 'The chat was transferred to another agent.');
        notify_user($to, 'chat_transfer', 'Chat transferred to you', $s['guest_name'], 'employee/messages.php', 'high');
        audit('chat.transfer', 'live_chat_session', $sid, 'to ' . $to);
        break;
    case 'agent_close':
        chat_close($sid, 'The agent ended the chat.');
        audit('chat.close', 'live_chat_session', $sid);
        break;
    case 'agent_note':
        db_exec('INSERT INTO live_chat_internal_notes (session_id, user_id, note, created_at) VALUES (?,?,?,?)', [$sid, $me, mb_substr((string)($in['note'] ?? ''), 0, 1000), now_utc()]);
        break;
    case 'agent_block':
        db_exec('UPDATE live_chat_sessions SET blocked = 1 WHERE id = ?', [$sid]);
        chat_close($sid, 'This chat was closed by an agent.');
        audit('chat.block', 'live_chat_session', $sid, 'abusive participant reported');
        break;
    default:
        json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
json_out(['ok' => true]);
