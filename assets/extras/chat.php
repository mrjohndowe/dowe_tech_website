<?php
/** Site-owned live agent chat (PHP + database only). Real conversations only: a customer is shown an agent only after one accepts. */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function chat_departments(): array
{
    return ['general' => 'General support', 'emergency' => 'Emergency technology support', 'website' => 'Website Creation inquiry'];
}

function chat_on(): bool
{
    return cfg_bool('CHAT_ENABLED', true) && biz_bool('chat_enabled', true);
}

function chat_expire_stale(): void
{
    $mins = max(5, (int)biz('chat_timeout_minutes', '30'));
    $cut = gmdate('Y-m-d H:i:s', time() - $mins * 60);
    foreach (db_all("SELECT id FROM live_chat_sessions WHERE status IN ('waiting','active') AND last_activity_at < ?", [$cut]) as $s) {
        chat_close((int)$s['id'], 'This chat timed out due to inactivity.');
    }
    $ret = gmdate('Y-m-d H:i:s', time() - max(1, cfg_int('CHAT_RETENTION_DAYS', 30)) * 86400);
    db_exec("DELETE FROM live_chat_sessions WHERE status = 'closed' AND closed_at IS NOT NULL AND closed_at < ?", [$ret]);
}

function chat_agents(string $dept): array
{
    $rows = db_all("SELECT e.user_id, e.chat_max, e.chat_departments, u.display_name FROM employees e JOIN users u ON u.id = e.user_id WHERE e.chat_enabled = 1 AND e.chat_status = 'online' AND u.status = 'active'");
    $out = [];
    foreach ($rows as $r) {
        $deps = array_filter(array_map('trim', explode(',', (string)$r['chat_departments'])));
        $open = (int)db_val("SELECT COUNT(*) FROM live_chat_sessions WHERE agent_user_id = ? AND status = 'active'", [$r['user_id']]);
        if (($deps === [] || in_array($dept, $deps, true)) && $open < (int)$r['chat_max']) {
            $out[] = $r;
        }
    }
    return $out;
}

function chat_session_by_token(string $token): ?array
{
    return preg_match('/^[a-f0-9]{32}$/', $token) ? db_one('SELECT * FROM live_chat_sessions WHERE token_hash = ?', [hash('sha256', $token)]) : null;
}

function chat_add(int $sid, string $sender, ?int $uid, string $body, ?string $clientId = null): int
{
    if ($clientId !== null) {
        $dupe = db_val('SELECT id FROM live_chat_messages WHERE session_id = ? AND client_id = ?', [$sid, $clientId]);
        if ($dupe) {
            return (int)$dupe;
        }
    }
    $now = now_utc();
    $id = db_insert('INSERT INTO live_chat_messages (session_id, sender_type, sender_user_id, body, client_id, is_read, created_at) VALUES (?,?,?,?,?,0,?)',
        [$sid, $sender, $uid, mb_substr($body, 0, 1000), $clientId !== null ? mb_substr($clientId, 0, 40) : null, $now]);
    db_exec('UPDATE live_chat_sessions SET last_activity_at = ? WHERE id = ?', [$now, $sid]);
    return $id;
}

function chat_close(int $sid, string $why = 'This chat has ended.'): void
{
    $s = db_one('SELECT status FROM live_chat_sessions WHERE id = ?', [$sid]);
    if (!$s || $s['status'] === 'closed') {
        return;
    }
    chat_add($sid, 'system', null, $why);
    db_exec("UPDATE live_chat_sessions SET status = 'closed', closed_at = ? WHERE id = ?", [now_utc(), $sid]);
}

/** Messages visible to the customer (internal notes live in a separate table and are never returned). */
function chat_messages(int $sid, int $since, bool $forAgent): array
{
    $out = [];
    foreach (db_all('SELECT id, sender_type, body, client_id, created_at FROM live_chat_messages WHERE session_id = ? AND id > ? ORDER BY id LIMIT 200', [$sid, $since]) as $m) {
        $out[] = ['id' => (int)$m['id'], 'sender' => $m['sender_type'], 'body' => $m['body'], 'client_id' => $m['client_id'], 'at' => fmt_dt($m['created_at'], 'g:i A')];
    }
    return $out;
}

function chat_agent_name(array $s): string
{
    return $s['agent_user_id'] ? (string)db_val('SELECT display_name FROM users WHERE id = ?', [$s['agent_user_id']]) : '';
}

function chat_my_employee(): ?array
{
    return db_one('SELECT * FROM employees WHERE user_id = ?', [user_id()]);
}

/** Agents may handle: waiting chats (any, for acceptance) and chats assigned to them; administrators see all. */
function chat_agent_can(array $s): bool
{
    return can('chat.agent') && ((int)$s['agent_user_id'] === user_id() || in_array($s['status'], ['waiting', 'offline_message'], true) || can('settings.manage'));
}
