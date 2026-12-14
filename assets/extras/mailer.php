<?php
/**
 * Mail delivery. With MAIL_ENABLED=false (default) messages are written to storage/logs/outbox.log
 * (protected directory) so the application works without any paid or external service.
 * SMTP support: plain, STARTTLS (587) or implicit TLS (465), AUTH LOGIN.
 */
declare(strict_types=1);
defined('DOWE_BOOT') || exit;

function mail_clean_header(string $s): string
{
    return trim(str_replace(["\r", "\n", "\0"], ' ', $s));
}

function mail_wrap_html(string $title, string $htmlBody): string
{
    $logo = abs_url('assets/images/branding/logo-small.png');
    $file = APP_ROOT . '/templates/emails/layout.php';
    ob_start();
    include $file;
    return (string)ob_get_clean();
}

function mail_send(string $to, string $subject, string $text, ?string $html = null): bool
{
    $to = mail_clean_header($to);
    $subject = mail_clean_header($subject);
    if (!valid_email($to)) {
        return false;
    }
    $html ??= mail_wrap_html($subject, '<p>' . nl2br(e($text)) . '</p>');
    if (!cfg_bool('MAIL_ENABLED') || (string)cfg('MAIL_HOST', '') === '') {
        fs_ensure_dir(storage_path('logs'), 0750);
        file_put_contents(storage_path('logs/outbox.log'), '[' . gmdate('c') . "] TO: $to | SUBJECT: $subject\n" . $text . "\n----\n", FILE_APPEND | LOCK_EX);
        return true;
    }
    return smtp_send($to, $subject, $text, $html);
}

/** SMTP-specific CA bundle; never disable certificate or hostname validation. */
function smtp_tls_context(string $host)
{
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'peer_name' => $host];
    $ca = trim((string)cfg('MAIL_CA_FILE', ''));
    if ($ca !== '') {
        $ca = path_normalize($ca);
        if (preg_match('#(^|/)\.\.(/|$)#', $ca)) {
            throw new RuntimeException('Invalid SMTP CA file path.');
        }
        if (!path_is_safe_absolute($ca)) {
            if (str_contains($ca, ':') || str_starts_with($ca, '/')) {
                throw new RuntimeException('Invalid SMTP CA file path.');
            }
            $ca = app_path($ca);
        }
        // Test an actual read: Windows service ACLs can make is_readable() unreliable.
        $probe = is_file($ca) ? @fopen($ca, 'rb') : false;
        if ($probe === false) {
            throw new RuntimeException('Configured SMTP CA file is missing or unreadable.');
        }
        fclose($probe);
        $ssl['cafile'] = $ca;
    }
    return stream_context_create(['ssl' => $ssl]);
}

function smtp_send(string $to, string $subject, string $text, string $html): bool
{
    $host = (string)cfg('MAIL_HOST');
    $port = cfg_int('MAIL_PORT', 587);
    $enc = strtolower((string)cfg('MAIL_ENCRYPTION', 'tls'));
    $from = mail_clean_header((string)(cfg('MAIL_FROM_ADDRESS') ?: cfg('COMPANY_EMAIL')));
    $fromName = mail_clean_header((string)(cfg('MAIL_FROM_NAME') ?: company_name()));
    if (!valid_email($from) || !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
        return false;
    }
    $errno = 0;
    $errstr = '';
    try {
        $context = smtp_tls_context($host);
    } catch (RuntimeException $e) {
        app_log('application', 'error', 'SMTP configuration error: ' . $e->getMessage());
        return false;
    }
    $fp = stream_socket_client(($enc === 'ssl' || $port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) {
        app_log('application', 'error', 'SMTP connect failed: ' . $errstr);
        return false;
    }
    stream_set_timeout($fp, 10);
    $read = static function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 512)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $out;
    };
    $cmd = static function (string $c) use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        return $read();
    };
    try {
        $read();
        $cmd('EHLO ' . (preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost'));
        if ($enc === 'tls' && $port !== 465) {
            if (!str_starts_with($cmd('STARTTLS'), '220') || !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed');
            }
            $cmd('EHLO localhost');
        }
        if ((string)cfg('MAIL_USERNAME', '') !== '') {
            $cmd('AUTH LOGIN');
            $cmd(base64_encode((string)cfg('MAIL_USERNAME')));
            if (!str_starts_with($cmd(base64_encode((string)cfg('MAIL_PASSWORD'))), '235')) {
                throw new RuntimeException('SMTP authentication failed');
            }
        }
        $cmd('MAIL FROM:<' . $from . '>');
        if (!str_starts_with($cmd('RCPT TO:<' . $to . '>'), '25')) {
            throw new RuntimeException('Recipient rejected');
        }
        $cmd('DATA');
        $b = 'b' . bin2hex(random_bytes(8));
        $msg = 'From: ' . $fromName . ' <' . $from . ">\r\nTo: <" . $to . ">\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nDate: " . date('r')
            . "\r\nContent-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n--$b\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . $text
            . "\r\n--$b\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n" . $html . "\r\n--$b--";
        $msg = preg_replace('/^\./m', '..', str_replace("\r\n", "\n", $msg));
        $resp = $cmd(str_replace("\n", "\r\n", (string)$msg) . "\r\n.");
        $cmd('QUIT');
        fclose($fp);
        return str_starts_with($resp, '250');
    } catch (Throwable $e) {
        app_log('application', 'error', 'SMTP error: ' . $e->getMessage());
        fclose($fp);
        return false;
    }
}
